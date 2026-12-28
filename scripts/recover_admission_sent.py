#!/usr/bin/env python3
"""Recover confidently matched admission PDFs from the cPanel sender's Sent folder."""

import argparse
import base64
from collections import Counter, defaultdict
from datetime import timezone
from email import policy
from email.header import decode_header, make_header
from email.parser import BytesParser
from email.utils import getaddresses, parsedate_to_datetime
import hashlib
import html
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import unicodedata


ROOT = Path(__file__).resolve().parents[1]
ADMIT_SUBJECT = re.compile(r"^(?:📄\s*)?your admission letters?\b", re.I)
ADMIT_BODY = re.compile(r"congratulations[!.\s]+you have been admitted\b", re.I)
ATTACHED_LETTER = re.compile(r"official admission letter(?:\(s\)|s)? attached", re.I)
LETTER = re.compile(r"\b(?:letter (?:of )?(?:admission|acceptance|offer)|"
                    r"(?:admission|acceptance|offer) letter|offer of (?:admission|acceptance)|"
                    r"lettre d admission|lettre d acceptation|loa)\b")
ADMISSION_CONTEXT = re.compile(r"\b(?:admission|offer|acceptance|admitted|admissibilite)\b")
NON_LETTER = re.compile(r"\b(?:requirements|checklist|invoice|contract|request|"
                        r"sample|template|reminder|application form|brochure)\b")

PHP_BOOTSTRAP = """
require 'db.php';
require 'helpers/admission_report.php';
"""
PHP_CANDIDATES = """
require 'helpers/mailer.php';
$mailer = app_admission_mailer();
$apps = pcvc_admission_report_rows($conn, ['start' => '1000-01-01', 'end' => '9999-12-31']);
echo json_encode(['mailbox' => $mailer->Username, 'sender' => $mailer->From, 'apps' => $apps],
    JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
"""
PHP_STORE = """
$entry = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$source = $entry['source'];
if (!isset(PCVC_ADMISSION_SOURCES[$source])) {
    throw new RuntimeException('Invalid admission source.');
}
$id = (int)$entry['id'];
$hash = $entry['hash'];
$path = null;
$conn->begin_transaction();
try {
    $row = $conn->execute_query("SELECT email, admit FROM `{$source}` WHERE id = ? FOR UPDATE", [$id])->fetch_assoc();
    if (!$row || !(int)$row['admit'] || strcasecmp(trim($row['email']), $entry['recipient']) !== 0) {
        echo '"changed"';
        return;
    }
    $existing = $conn->execute_query(
        'SELECT storage_name, content_sha256, pcloud_file_id FROM applicant_admission_letters
         WHERE application_source = ? AND application_id = ?', [$source, $id]
    );
    foreach ($existing as $letter) {
        $file = pcvc_admission_letter_path($letter['storage_name']);
        $existingHash = $letter['content_sha256'] ?? ($file ? hash_file('sha256', $file) : null);
        if ($existingHash === $hash && ($file || $letter['pcloud_file_id'])) {
            echo '"existing"';
            return;
        }
    }
    if (!$entry['apply']) {
        echo '"matched"';
        return;
    }
    $pdf = base64_decode($entry['pdf'], true);
    if (!is_string($pdf) || !str_starts_with($pdf, '%PDF-') || hash('sha256', $pdf) !== $hash) {
        throw new RuntimeException('Invalid admission PDF.');
    }
    $directory = pcvc_admission_letter_directory();
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Admission archive is unavailable.');
    }
    $storage = bin2hex(random_bytes(16)) . '.pdf';
    $path = $directory . '/' . $storage;
    umask(0077);
    if (file_put_contents($path, $pdf) !== strlen($pdf)) {
        throw new RuntimeException('Could not store recovered admission PDF.');
    }
    $conn->execute_query(
        "INSERT INTO applicant_admission_letters (application_source, application_id, university_name,
            original_name, storage_name, uploaded_by, content_sha256, sent_message_id, sent_at, archive_origin)
         VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?, 'sent_mail')",
        [$source, $id, $entry['university'], $entry['filename'], $storage, $hash, $entry['message_id'], $entry['sent']]
    );
    $conn->commit();
    $path = null;
    echo '"recovered"';
} finally {
    $conn->rollback();
    if ($path !== null) {
        @unlink($path);
    }
}
"""


def php(code, entry=None):
    result = subprocess.run(
        ["php", "-d", "display_errors=stderr", "-r", PHP_BOOTSTRAP + code],
        input=json.dumps(entry).encode("utf-8") if entry is not None else b"",
        cwd=str(ROOT), stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=True,
    )
    return json.loads(result.stdout.decode("utf-8"))


def normalized(text):
    text = unicodedata.normalize("NFKD", str(text or "").casefold())
    text = "".join(char for char in text if not unicodedata.combining(char))
    return " ".join(re.findall(r"[^\W_]+", text))


def contains(text, phrase):
    return bool(phrase) and f" {phrase} " in f" {text} "


def message_text(message):
    body = message.get_body(preferencelist=("html", "plain"))
    if body is None:
        return ""
    content = body.get_content()
    return " ".join(html.unescape(re.sub(r"<[^>]*>", " ", content)).split())


def pdf_text(payload):
    ghostscript = os.environ.get("PCVC_GHOSTSCRIPT") or shutil.which("gs")
    if not ghostscript:
        return ""
    try:
        result = subprocess.run(
            [ghostscript, "-dSAFER", "-dBATCH", "-dNOPAUSE", "-dQUIET",
             "-dLastPage=4", "-sDEVICE=txtwrite", "-sOutputFile=-", "-"],
            input=payload, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=12, check=True,
        )
    except (OSError, subprocess.SubprocessError):
        return ""
    return normalized(result.stdout.decode("utf-8", errors="replace"))


def recipient_application(apps, evidence, sent, exact_template):
    eligible = [
        row for row in apps
        if row["applied_on"] <= sent.date().isoformat()
    ]
    named = [
        row for row in eligible
        if contains(evidence, normalized(row["name"]))
        or contains(evidence, normalized(f"{row['last_name']} {row['first_name']}"))
    ]
    schools = [
        row for row in (named or eligible)
        if any(contains(evidence, normalized(school)) for school in row["university"].split(", "))
    ]
    if not exact_template and (not named or not schools):
        return None
    matches = schools or named or eligible
    if len(matches) == 1 and matches[0]["admitted"]:
        return matches[0]
    return None


def recover(directory, mailbox, sender, candidates, apply):
    results = Counter()
    examined = set()
    for path in sorted(directory.glob("*/*")):
        if path.parent.name not in {"cur", "new"} or not path.is_file() or path.is_symlink():
            continue
        results["messages_checked"] += 1
        try:
            with path.open("rb") as mail_file:
                message = BytesParser(policy=policy.default).parse(mail_file)
            if not any(address.casefold() in {mailbox, sender}
                       for _, address in getaddresses(message.get_all("From", []))):
                continue
            subject = str(make_header(decode_header(str(message.get("Subject", "")))))
            body = message_text(message)
            template = bool(ADMIT_SUBJECT.search(subject) or
                            (ADMIT_BODY.search(body) and ATTACHED_LETTER.search(body)))
            documents = []
            for part in message.walk():
                original = part.get_filename() or ""
                if part.get_content_type() != "application/pdf" and not original.casefold().endswith(".pdf"):
                    continue
                original = original or "Admission letter.pdf"
                filename = normalized(original)
                if not template and (
                    not (LETTER.search(filename) or ADMISSION_CONTEXT.search(normalized(subject)))
                    or NON_LETTER.search(filename)
                ):
                    continue
                payload = part.get_payload(decode=True)
                if isinstance(payload, bytes) and payload.startswith(b"%PDF-"):
                    documents.append((original, payload))
            if not documents:
                if template or LETTER.search(normalized(subject)):
                    results["candidate_messages_without_pdf"] += 1
                continue
            results["candidate_pdfs"] += len(documents)
            recipients = getaddresses(message.get_all("To", []))
            sent = parsedate_to_datetime(str(message.get("Date", "")))
            if sent.tzinfo is None:
                sent = sent.replace(tzinfo=timezone.utc)
            sent = sent.astimezone(timezone.utc)
            identifier = str(message.get("Message-ID", "")).strip()[:255] or None
        except (ValueError, LookupError, TypeError):
            results["unreadable_messages"] += 1
            continue
        for original, payload in documents:
            evidence = normalized(" ".join([subject, body, original] + [name for name, _ in recipients]))
            recipient_emails = {address.casefold() for _, address in recipients if address}
            application = None
            if len(recipient_emails) == 1:
                address = next(iter(recipient_emails))
                records = candidates[address]
                if template:
                    application = recipient_application(records, evidence, sent, True)
                elif any(record["admitted"] for record in records):
                    text = pdf_text(payload)
                    if LETTER.search(text) or re.search(r"\b(?:offered admission|offer you admission|"
                                                         r"been admitted|been accepted|offer you a place)\b", text):
                        application = recipient_application(records, text, sent, False)
                        evidence += " " + text
            if not application:
                results["unmatched_pdfs"] += 1
                continue
            digest = hashlib.sha256(payload).hexdigest()
            key = (application["source"], application["id"], digest)
            if key in examined:
                results["duplicate_pdfs"] += 1
                continue
            examined.add(key)
            schools = [school for school in application["university"].split(", ")
                       if contains(evidence, normalized(school))]
            university = schools[0] if len(schools) == 1 else application["university"]
            name = re.sub(r"[^a-zA-Z0-9 _-]+", "_", Path(original.replace("\\", "/")).stem)
            entry = {
                "source": application["source"], "id": application["id"], "recipient": address,
                "hash": digest, "university": university[:255] or "Admission letter",
                "filename": (name[:180].strip(" _") or "Admission letter") + ".pdf",
                "message_id": identifier, "sent": sent.strftime("%Y-%m-%d %H:%M:%S"), "apply": apply,
            }
            if apply:
                entry["pdf"] = base64.b64encode(payload).decode("ascii")
            try:
                results[php(PHP_STORE, entry)] += 1
            except (subprocess.SubprocessError, ValueError):
                results["archive_errors"] += 1
    return dict(results)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--apply", action="store_true", help="Attach matched PDFs. Default is a dry run.")
    args = parser.parse_args()
    try:
        data = php(PHP_CANDIDATES)
    except (subprocess.SubprocessError, ValueError):
        parser.exit(2, "Could not load the MIS admission sender and applications.\n")
    mailbox = data["mailbox"].casefold()
    user, separator, domain = mailbox.partition("@")
    if not separator or not re.fullmatch(r"[a-z0-9_+.-]+", user) or not re.fullmatch(r"[a-z0-9.-]+", domain):
        parser.exit(2, "The configured admission mailbox is invalid.\n")
    directory = Path.home() / "mail" / domain / user / ".Sent"
    if not directory.is_dir():
        parser.exit(2, "The configured admission mailbox has no accessible Sent folder.\n")
    candidates = defaultdict(list)
    for row in data["apps"]:
        if row["email"]:
            candidates[row["email"].strip().casefold()].append(row)
    results = recover(directory, mailbox, data["sender"].casefold(), candidates, args.apply)
    print(json.dumps(results, sort_keys=True))
    raise SystemExit(int(results.get("archive_errors", 0) > 0))


if __name__ == "__main__":
    main()
