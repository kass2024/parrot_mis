const initial = JSON.parse(document.getElementById('mandate-catalog').textContent);
const country = document.getElementById('country');
const institution = document.getElementById('institution');
const program = document.getElementById('program');
const specialization = document.getElementById('specialization');
const specializationLabel = document.getElementById('specialization-label');
const status = document.getElementById('catalog-status');
const submit = document.getElementById('submit-mandate');
const select2 = window.jQuery?.fn?.select2 ? window.jQuery : null;
let requestNumber = 0;
let programs = [];

function setOptions(select, prompt, options, selected = '') {
    select.replaceChildren(new Option(prompt, ''), ...options.map(([id, text, keywords = '']) => {
        const option = new Option(text, id);
        if (keywords) option.dataset.search = keywords;
        return option;
    }));
    select.value = options.some(([id]) => String(id) === String(selected)) ? selected : '';
    select.disabled = options.length === 0;
    if (select2 && select !== specialization) select2(select).trigger('change.select2');
}

function normalize(value) {
    return value.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
}

function matchChoice(params, choice) {
    const words = normalize(params.term ?? '').match(/[\p{L}\p{N}]+/gu) ?? [];
    const searchable = normalize(choice.text + ' ' + (choice.element?.dataset.search ?? ''));
    return words.every(word => searchable.includes(word)) ? choice : null;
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
        if (select2) select2(institution).trigger('change.select2');
        status.textContent = 'Could not load programs. Choose the institution again to retry.';
    }
}

function updateInstitutions(selected = '') {
    setOptions(institution, 'Choose an institution', initial.institutions
        .filter(item => item.country === country.value)
        .map(item => [item.id, item.name]), selected);
}

for (const [select, onChange] of [
    [country, () => { updateInstitutions(); loadPrograms(); }],
    [institution, () => loadPrograms()],
    [program, () => updateSpecializations()],
]) {
    if (select2) {
        select2(select).select2({
            width: '100%',
            placeholder: select.options[0].text,
            dropdownParent: select2('.mandate-public'),
            minimumResultsForSearch: 0,
            matcher: matchChoice,
        }).on('change.eduMandate', onChange);
    } else {
        select.addEventListener('change', onChange);
    }
}
document.querySelectorAll('input[type="file"]').forEach(field => {
    field.addEventListener('change', () => {
        const oversize = [...field.files].some(file => file.size > 8 * 1024 * 1024);
        field.setCustomValidity(oversize ? 'Each document must be 8 MB or less.' : '');
        if (oversize) field.reportValidity();
    });
});
updateInstitutions(initial.institution);
loadPrograms(initial.program, initial.specialization);
