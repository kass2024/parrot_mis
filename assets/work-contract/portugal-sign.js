const form = document.getElementById('portugal-contract-form');
const pad = document.getElementById('portugal-signature');
const context = pad.getContext('2d');
const signature = document.getElementById('portugal-signature-value');
const message = document.getElementById('portugal-sign-message');
let pointer = null;
let hasInk = false;

context.strokeStyle = '#161616';
context.lineWidth = 3;
context.lineCap = 'round';
context.lineJoin = 'round';

function position(event) {
    const bounds = pad.getBoundingClientRect();
    return [(event.clientX - bounds.left) * pad.width / bounds.width,
        (event.clientY - bounds.top) * pad.height / bounds.height];
}

pad.addEventListener('pointerdown', event => {
    if (pointer !== null || event.button !== 0) return;
    pointer = event.pointerId;
    pad.setPointerCapture(pointer);
    context.beginPath();
    context.moveTo(...position(event));
});
pad.addEventListener('pointermove', event => {
    if (event.pointerId !== pointer) return;
    context.lineTo(...position(event));
    context.stroke();
    hasInk = true;
});
for (const event of ['pointerup', 'pointercancel', 'lostpointercapture']) {
    pad.addEventListener(event, () => { pointer = null; });
}
document.getElementById('portugal-clear').addEventListener('click', () => {
    context.clearRect(0, 0, pad.width, pad.height);
    hasInk = false;
    signature.value = '';
    message.textContent = '';
});
form.addEventListener('submit', event => {
    if (!hasInk) {
        event.preventDefault();
        message.textContent = 'Draw your signature before submitting.';
        pad.scrollIntoView({block: 'center'});
        return;
    }
    signature.value = pad.toDataURL('image/png');
    form.querySelector('button[type=submit]').disabled = true;
    message.textContent = 'Saving the signed agreement…';
});
