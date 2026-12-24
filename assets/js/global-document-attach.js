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
        form.querySelector("[data-new]").hidden = target.value !== "new";
        form.querySelector("[data-existing]").hidden = !target.value || target.value === "new";
    };
    target.addEventListener("change", setFields);
    setFields();
});

const uploadForm = document.getElementById("global-upload");
if (uploadForm) {
    const input = document.getElementById("documents");
    const dropZone = document.getElementById("drop-zone");
    const queue = document.getElementById("upload-queue");
    const status = document.getElementById("upload-state");
    const submit = uploadForm.querySelector("button[type=submit]");
    const files = [];
    let busy = false;

    function renderQueue() {
        queue.replaceChildren();
        for (const entry of files) {
            const row = document.createElement("li");
            const name = document.createElement("strong");
            name.textContent = entry.file.name;
            const state = document.createElement("span");
            state.textContent = entry.message;
            row.append(name, state);
            if (!busy && entry.state !== "done") {
                const remove = document.createElement("button");
                remove.type = "button";
                remove.className = "secondary";
                remove.textContent = "Remove";
                remove.setAttribute("aria-label", "Remove " + entry.file.name);
                remove.addEventListener("click", () => {
                    files.splice(files.indexOf(entry), 1);
                    renderQueue();
                });
                row.append(remove);
            }
            queue.append(row);
        }
        submit.disabled = busy || !files.some(entry => entry.state !== "done");
        input.disabled = busy;
    }

    function addFiles(picked) {
        if (busy) return;
        let skipped = 0;
        for (const file of picked) {
            if (file.size === 0 || file.size > 8388608 || !/\.(pdf|docx|jpe?g|png|webp)$/i.test(file.name)) {
                skipped += 1;
                continue;
            }
            files.push({ file, state: "queued", message: "Ready" });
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
        const pending = files.filter(entry => entry.state !== "done");
        renderQueue();
        for (const [index, entry] of pending.entries()) {
            status.textContent = "Processing file " + (index + 1) + " of " + pending.length;
            entry.message = "Uploading and analyzing…";
            renderQueue();
            try {
                const body = new FormData(uploadForm);
                body.set("document", entry.file);
                const response = await fetch(location.href, { method: "POST", body });
                const result = await response.json();
                if (!response.ok || !result.ok) throw new Error(result.error || "Please retry.");
                entry.state = "done";
                entry.message = result.duplicate ? "Already received" : "Received for review";
            } catch (error) {
                entry.state = "failed";
                entry.message = error instanceof SyntaxError ? "Processing interrupted. Retry this file." : (error.message || "Please retry.");
            }
        }
        busy = false;
        const failed = pending.filter(entry => entry.state === "failed").length;
        status.textContent = failed ? failed + " file(s) need a retry." : "Documents received for staff review.";
        renderQueue();
    });
}
