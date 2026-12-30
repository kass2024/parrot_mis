"use strict";

const copyLink = document.getElementById("copy-link");
copyLink?.addEventListener("click", async () => {
    const field = document.getElementById("share-link");
    const status = document.getElementById("copy-status");
    try {
        await navigator.clipboard.writeText(field.value);
        status.textContent = "Link copied.";
    } catch {
        field.select();
        status.textContent = "The link is selected. Copy it using your device.";
    }
});

document.querySelectorAll(".review").forEach(form => {
    const target = form.elements.target;
    const setFields = () => {
        form.querySelector("[data-manual]").hidden = target.value !== "manual";
        const override = form.querySelector("[data-identity-override]");
        if (override) override.hidden = target.value !== "manual";
        form.querySelector("[data-new]").hidden = target.value !== "new";
        form.querySelector("[data-existing]").hidden = !target.value || target.value === "new";
        const matches = form.querySelector("[data-matches]");
        if (matches) matches.hidden = target.value !== "existing";
    };
    target.addEventListener("change", setFields);
    form.addEventListener("submit", event => {
        if (form.dataset.saving) {
            event.preventDefault();
            return;
        }
        if (!form.querySelector('[name="ids[]"]:checked') ||
            (target.value === "existing" && !form.querySelector('[name="application_ids[]"]:checked'))) {
            event.preventDefault();
            alert("Select the documents and their matching applications.");
            return;
        }
        form.dataset.saving = "1";
        form.querySelector("[data-attach-progress]").hidden = false;
    });
    setFields();
});

const uploadForm = document.getElementById("global-upload");
if (uploadForm) {
    const input = document.getElementById("documents");
    const dropZone = document.getElementById("drop-zone");
    const queue = document.getElementById("upload-queue");
    const status = document.getElementById("upload-state");
    const submit = uploadForm.querySelector("button[type=submit]");
    const report = document.getElementById("download-batch-report");
    const batch = uploadForm.elements.batch.value;
    const files = [];
    let busy = false;
    let pollTimer;
    const retriedReadyFiles = new Set();

    function renderQueue() {
        queue.replaceChildren();
        for (const entry of files) {
            const row = document.createElement("li");
            row.className = "upload-item";
            const header = document.createElement("div");
            header.className = "upload-item-header";
            const name = document.createElement("strong");
            name.textContent = entry.name;
            const type = document.createElement("span");
            type.className = "type-tag";
            type.textContent = entry.type || "Type pending";
            header.append(name, type);
            if (!busy && entry.file && !entry.id) {
                const remove = document.createElement("button");
                remove.type = "button";
                remove.className = "secondary";
                remove.textContent = "Remove";
                remove.setAttribute("aria-label", "Remove " + entry.name);
                remove.addEventListener("click", () => {
                    files.splice(files.indexOf(entry), 1);
                    renderQueue();
                });
                header.append(remove);
            }
            const bar = document.createElement("progress");
            bar.max = 100;
            bar.value = entry.uploadPercent;
            bar.setAttribute("aria-label", "Upload progress for " + entry.name);
            const stage = document.createElement("span");
            stage.className = "upload-stage";
            stage.textContent = entry.message;
            row.append(header, bar, stage);
            queue.append(row);
        }
        submit.disabled = busy || !files.some(entry => entry.file && !entry.id);
        input.disabled = busy;
        if (report) report.hidden = busy || !files.some(entry => entry.id);
    }

    function updateStatus(entry, result) {
        entry.id = result.id;
        entry.type = result.type;
        entry.state = result.state;
        entry.uploadPercent = 100;
        entry.message = ({
            processing: "Upload complete · Analyzing with Gemini",
            ready: "Upload complete · Waiting for attachment",
            review: result.split_review ? "PDF saved in Other documents · Staff will review the page boundaries" : "Saved in Other documents · Staff review",
            attached: result.created ? "Attached · New application created" : "Attached to MIS",
            duplicate: "Already on file in MIS",
            split: "Split into " + result.split_count + " documents · Follow their status below",
        })[result.state] || "Waiting for staff review";
    }

    async function refreshProgress() {
        if (busy) {
            scheduleProgress();
            return;
        }
        const url = new URL(location.href);
        url.searchParams.set("action", "status");
        url.searchParams.set("batch", batch);
        try {
            const response = await fetch(url, { cache: "no-store" });
            if (response.status === 403 || response.status === 404) return;
            if (!response.ok) throw new Error("Status unavailable");
            const result = await response.json();
            for (const file of result.files) {
                let entry = files.find(row => row.id === file.id);
                if (!entry) {
                    entry = { name: file.name };
                    files.push(entry);
                }
                updateStatus(entry, file);
            }
            renderQueue();
            const ready = result.files.filter(file => file.state === "ready" && !retriedReadyFiles.has(file.id));
            if (ready.length) {
                ready.forEach(file => retriedReadyFiles.add(file.id));
                status.textContent = "Resuming attachment for the files already uploaded…";
                try {
                    await fileBatch();
                    void refreshProgress();
                    return;
                } catch {
                    status.textContent = "Files received. Staff can retry the remaining attachments.";
                }
            }
            if (files.length && !files.some(entry => entry.file && !entry.id)
                && files.every(entry => ["attached", "duplicate", "split", "review"].includes(entry.state))) {
                status.textContent = files.some(entry => entry.state === "review")
                    ? "All files are saved in MIS. Unassigned files are in Other documents."
                    : "All files are on file in MIS.";
                return;
            }
        } catch {
            // A later status check can recover from a temporary connection problem.
        }
        if (files.some(entry => entry.id && !["attached", "duplicate", "split", "review"].includes(entry.state))) scheduleProgress();
    }

    function scheduleProgress() {
        clearTimeout(pollTimer);
        pollTimer = setTimeout(refreshProgress, 6000);
    }

    async function fileBatch() {
        const body = new FormData(uploadForm);
        body.set("action", "file_batch");
        const response = await fetch(location.href, { method: "POST", body });
        if (!response.ok || !(await response.json()).ok) throw new Error("Attachment unavailable");
    }

    function uploadFile(entry) {
        const body = new FormData(uploadForm);
        body.set("document", entry.file);
        return new Promise((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            xhr.open("POST", location.href);
            xhr.timeout = 165000;
            xhr.upload.onprogress = event => {
                if (!event.lengthComputable) return;
                const percent = Math.round(event.loaded / event.total * 100);
                const message = "Uploading · " + percent + "%";
                if (entry.message === message) return;
                entry.message = message;
                entry.uploadPercent = percent;
                renderQueue();
            };
            xhr.upload.onload = () => {
                entry.message = "Upload complete · Analyzing with Gemini";
                entry.uploadPercent = 100;
                renderQueue();
            };
            xhr.onload = () => {
                const result = xhr.response;
                if (xhr.status >= 200 && xhr.status < 300 && result?.ok) resolve(result.file);
                else reject(new Error(result?.error || "Processing interrupted. Retry this file."));
            };
            xhr.onerror = xhr.ontimeout = () => reject(new Error("Connection interrupted. Retry this file."));
            xhr.responseType = "json";
            xhr.send(body);
        });
    }

    function addFiles(picked) {
        if (busy) return;
        let skipped = 0;
        for (const file of picked) {
            if (file.size === 0 || file.size > 8388608 || !/\.(pdf|docx|jpe?g|png|webp)$/i.test(file.name)) {
                skipped += 1;
                continue;
            }
            files.push({ file, name: file.name, uploadPercent: 0, message: "Ready to upload" });
        }
        status.textContent = skipped ? skipped + " skipped. Check the file type and 8 MB limit." : "";
        renderQueue();
    }

    input.addEventListener("change", () => {
        addFiles(input.files);
        input.value = "";
    });
    dropZone.addEventListener("dragover", event => {
        event.preventDefault();
        if (!busy) dropZone.classList.add("active");
    });
    dropZone.addEventListener("dragleave", () => dropZone.classList.remove("active"));
    dropZone.addEventListener("drop", event => {
        event.preventDefault();
        dropZone.classList.remove("active");
        addFiles(event.dataTransfer.files);
    });
    uploadForm.addEventListener("submit", async event => {
        event.preventDefault();
        if (busy) return;
        busy = true;
        clearTimeout(pollTimer);
        const pending = files.filter(entry => entry.file && !entry.id);
        renderQueue();
        const url = new URL(location.href);
        url.searchParams.set("batch", batch);
        history.replaceState(null, "", url);
        let failed = 0;
        for (const [index, entry] of pending.entries()) {
            status.textContent = "Processing file " + (index + 1) + " of " + pending.length;
            entry.message = "Uploading";
            entry.uploadPercent = 0;
            renderQueue();
            try {
                const result = await uploadFile(entry);
                const existing = files.find(file => file !== entry && file.id === result.id);
                if (existing) files.splice(files.indexOf(entry), 1);
                updateStatus(existing || entry, result);
            } catch (error) {
                failed += 1;
                entry.message = error.message;
                entry.uploadPercent = 0;
            }
        }
        let filingError = false;
        if (pending.length > failed) {
            status.textContent = "Matching applicants and attaching documents to MIS…";
            try {
                await fileBatch();
            } catch {
                filingError = true;
            }
        }
        busy = false;
        status.textContent = failed ? failed + " file(s) need a retry."
            : filingError ? "Files received. Staff can review the remaining attachments."
                : "Upload complete. Check each file’s attachment status below.";
        renderQueue();
        void refreshProgress();
    });
    void refreshProgress();
}
