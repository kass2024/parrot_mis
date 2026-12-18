const initial = JSON.parse(document.getElementById('mandate-catalog').textContent);
const country = document.getElementById('country');
const institution = document.getElementById('institution');
const program = document.getElementById('program');
const specialization = document.getElementById('specialization');
const specializationLabel = document.getElementById('specialization-label');
const status = document.getElementById('catalog-status');
const submit = document.getElementById('submit-mandate');
const allOptions = new Map();
let requestNumber = 0;
let programs = [];

function renderOptions(select, prompt, options, selected) {
    select.replaceChildren(new Option(prompt, ''), ...options.map(([id, text]) => new Option(text, id)));
    select.value = options.some(([id]) => String(id) === String(selected)) ? selected : '';
}

function setOptions(select, prompt, options, selected = '') {
    renderOptions(select, prompt, options, selected);
    select.disabled = options.length === 0;
    const search = document.getElementById(select.id + '-search');
    if (!search) return;
    allOptions.set(select, {prompt, options});
    search.value = '';
    search.disabled = select.disabled;
    document.getElementById(select.id + '-search-status').textContent = '';
}

function normalize(value) {
    return value.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
}

function matchingOptions(select, query) {
    const words = normalize(query).match(/[\p{L}\p{N}]+/gu) ?? [];
    return allOptions.get(select).options.filter(([, label, keywords = '']) => {
        const text = normalize(label + ' ' + keywords);
        return words.every(word => text.includes(word));
    });
}

function bindSearch(select) {
    const input = document.getElementById(select.id + '-search');
    const feedback = document.getElementById(select.id + '-search-status');
    input.addEventListener('input', () => {
        const {prompt, options} = allOptions.get(select);
        const selected = select.value;
        const matching = matchingOptions(select, input.value);
        const filtered = new Set(matching);
        // Keep the current selection when a different choice is being searched.
        const visible = options.filter(option => filtered.has(option) || String(option[0]) === selected);
        renderOptions(select, matching.length ? prompt : 'No matching options', visible, selected);
        feedback.textContent = !input.value.trim() ? '' : matching.length
            ? matching.length + (matching.length === 1 ? ' match' : ' matches') : 'No matches';
    });
    input.addEventListener('keydown', event => {
        if (!['Enter', 'ArrowDown', 'Escape'].includes(event.key)) return;
        event.preventDefault();
        if (event.key === 'Escape') {
            input.value = '';
            input.dispatchEvent(new Event('input'));
            return;
        }
        const matches = matchingOptions(select, input.value);
        if (!matches.length) return;
        if (event.key === 'Enter' && matches.length === 1) {
            select.value = matches[0][0];
            select.dispatchEvent(new Event('change'));
        }
        select.focus();
    });
}

function programDetails(program) {
    const level = program.study_level === 'Not specified' ? '' : program.study_level;
    return [level, program.campus].filter(Boolean);
}

function updateSpecializations(selected = '') {
    const choice = programs.find(item => String(item.id) === program.value);
    const options = choice?.specializations.split(/\s*;\s*/).filter(Boolean) ?? [];
    setOptions(specialization, 'Choose a specialization', options.map(value => [value, value]), selected);
    specializationLabel.hidden = options.length === 0;
    submit.disabled = !choice;
}

async function loadPrograms(selectedProgram = '', selectedSpecialization = '') {
    const activeRequest = ++requestNumber;
    const schoolId = institution.value;
    programs = [];
    status.textContent = '';
    setOptions(program, 'Choose a program', []);
    updateSpecializations();
    if (!schoolId) return;
    status.textContent = 'Loading programs…';
    try {
        const response = await fetch('edu-mandate.php?programs=' + encodeURIComponent(schoolId));
        if (!response.ok) throw new Error();
        const result = await response.json();
        if (requestNumber !== activeRequest) return;
        programs = result;
        setOptions(program, 'Choose a program', programs.map(item =>
            [item.id, [item.title, ...programDetails(item)].join(' · '), item.specializations]
        ), selectedProgram);
        status.textContent = programs.length ? '' : 'No programs listed for this institution.';
        updateSpecializations(selectedSpecialization);
    } catch {
        if (requestNumber !== activeRequest) return;
        institution.value = '';
        status.textContent = 'Could not load programs. Choose the institution again to retry.';
    }
}

function updateInstitutions(selected = '') {
    setOptions(institution, 'Choose an institution', initial.institutions
        .filter(item => item.country === country.value)
        .map(item => [item.id, item.name]), selected);
}

for (const select of [country, institution, program]) bindSearch(select);
country.addEventListener('change', () => { updateInstitutions(); loadPrograms(); });
institution.addEventListener('change', () => loadPrograms());
program.addEventListener('change', () => updateSpecializations());
document.querySelectorAll('input[type="file"]').forEach(field => {
    field.addEventListener('change', () => {
        const oversize = [...field.files].some(file => file.size > 8 * 1024 * 1024);
        field.setCustomValidity(oversize ? 'Each document must be 8 MB or less.' : '');
        if (oversize) field.reportValidity();
    });
});
setOptions(country, 'Choose a country', [...country.options].filter(option => option.value)
    .map(option => [option.value, option.text]), country.value);
updateInstitutions(initial.institution);
loadPrograms(initial.program, initial.specialization);
