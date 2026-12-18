(() => {
    const form = document.getElementById('mandate-form');
    const token = form.elements.token.value;
    const batch = form.elements.upload_batch.value;
    const initial = JSON.parse(document.getElementById('mandate-uploads').textContent);
    const endpoint = 'edu-mandate-upload.php';
    const maxBytes = 8 * 1024 * 1024;
    form.classList.add('live-uploads');
    form.addEventListener('submit', event => {
        const replacing = form.querySelector('[data-document-kind]:disabled');
        if (replacing) {
            event.preventDefault();
            replacing.closest('.document-row').scrollIntoView({block: 'center'});
        }
    });

    function requestData(action, id) {
        return new URLSearchParams({action, id, token, batch});
    }

    for (const input of form.querySelectorAll('[data-document-kind]')) {
        const kind = input.dataset.documentKind;
        const required = input.required;
        const list = document.getElementById(kind + '-uploads');
        const files = initial.filter(file => file.kind === kind)
            .map(file => ({...file, state: 'uploaded'}));
        input.required = false;

        function updateValidity() {
            const pending = files.some(file => file.state === 'uploading' || file.state === 'removing');
            const failed = files.some(file => file.state === 'failed');
            const missing = required && !files.some(file => file.state === 'uploaded');
            input.setCustomValidity(pending ? 'Wait for this document to finish processing.'
                : failed ? 'Retry or remove the failed upload.'
                : missing ? 'Upload the required document.' : '');
        }

        function draw() {
            list.replaceChildren();
            for (const entry of files) {
                const row = document.createElement('li');
                const text = document.createElement('div');
                const name = document.createElement('strong');
                name.textContent = entry.name;
                const detail = document.createElement('small');
                detail.textContent = entry.state === 'uploading' ? 'Uploading…'
                    : entry.state === 'removing' ? 'Removing…'
                    : entry.error || 'Uploaded';
                text.append(name, detail);
                if (entry.state === 'uploading') {
                    const progress = document.createElement('progress');
                    progress.max = 100;
                    progress.value = entry.percent || 0;
                    progress.setAttribute('aria-label', 'Uploading ' + entry.name);
                    entry.progress = progress;
                    text.append(progress);
                }
                if (entry.state === 'uploaded') {
                    const hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.name = 'upload_ids[]';
                    hidden.value = entry.id;
                    text.append(hidden);
                }
                const controls = document.createElement('div');
                controls.className = 'upload-controls';
                if (entry.state === 'failed' && entry.file && entry.file.size <= maxBytes) {
                    controls.append(actionButton('Retry', () => upload(entry)));
                }
                if (entry.state !== 'removing') {
                    const remove = actionButton('Remove', () => removeUpload(entry));
                    remove.setAttribute('aria-label', 'Remove ' + entry.name);
                    controls.append(remove);
                }
                row.append(text, controls);
                list.append(row);
            }
            updateValidity();
        }

        function actionButton(label, action) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'button secondary upload-action';
            button.textContent = label;
            button.addEventListener('click', action);
            return button;
        }

        function upload(entry) {
            if (entry.file.size > maxBytes) {
                entry.state = 'failed';
                entry.error = 'Each file must be 8 MB or less.';
                draw();
                return;
            }
            const xhr = new XMLHttpRequest();
            entry.request = xhr;
            entry.percent = 0;
            entry.state = 'uploading';
            entry.error = '';
            draw();
            xhr.open('POST', endpoint);
            xhr.responseType = 'json';
            xhr.timeout = 180000;
            xhr.upload.addEventListener('progress', event => {
                if (!event.lengthComputable || entry.state !== 'uploading') return;
                entry.percent = Math.round((event.loaded / event.total) * 100);
                if (entry.progress) entry.progress.value = entry.percent;
            });
            function complete() {
                if (entry.request !== xhr || entry.state !== 'uploading') return;
                entry.request = null;
                if (xhr.status >= 200 && xhr.status < 300 && xhr.response?.ok) {
                    entry.state = 'uploaded';
                    entry.name = xhr.response.name;
                    entry.file = null;
                } else {
                    entry.state = 'failed';
                    entry.error = xhr.response?.message || 'Upload failed. Retry or remove this file.';
                }
                draw();
            }
            for (const event of ['load', 'error', 'timeout']) xhr.addEventListener(event, complete);
            const body = new FormData();
            for (const [key, value] of requestData('upload', entry.id)) body.set(key, value);
            body.set('kind', kind);
            body.set('file', entry.file);
            xhr.send(body);
        }

        async function removeUpload(entry) {
            const previous = entry.state;
            entry.state = 'removing';
            entry.request?.abort();
            entry.request = null;
            draw();
            try {
                const response = await fetch(endpoint, {method: 'POST', body: requestData('remove', entry.id)});
                if (!response.ok) throw new Error();
                files.splice(files.indexOf(entry), 1);
                draw();
                return true;
            } catch {
                entry.state = previous === 'uploaded' ? 'uploaded' : 'failed';
                entry.error = 'Could not remove this file. Try again.';
                draw();
                return false;
            }
        }

        input.addEventListener('change', async () => {
            const chosen = [...input.files];
            input.value = '';
            if (!chosen.length) return;
            if (!input.multiple && files.length) {
                input.disabled = true;
                const removed = await Promise.all([...files].map(removeUpload));
                input.disabled = false;
                if (removed.includes(false)) {
                    updateValidity();
                    return;
                }
            }
            for (const file of chosen) {
                const id = Array.from(crypto.getRandomValues(new Uint8Array(16)), value => value.toString(16).padStart(2, '0')).join('');
                const entry = {id, name: file.name, file};
                files.push(entry);
                upload(entry);
            }
        });
        draw();
    }
})();
