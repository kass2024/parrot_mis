const initial = JSON.parse(document.getElementById('mandate-catalog').textContent);
const country = document.getElementById('country');
const institution = document.getElementById('institution');
const program = document.getElementById('program');
const specialization = document.getElementById('specialization');
const specializationLabel = document.getElementById('specialization-label');
const status = document.getElementById('catalog-status');
const submit = document.getElementById('submit-mandate');
const search = document.getElementById('program-search');
const searchStatus = document.getElementById('search-status');
const resultList = document.getElementById('program-results');
let requestNumber = 0;
let searchTimer;
let searchRequest;
let programs = [];

function setOptions(select, prompt, options, selected = '') {
    select.replaceChildren(new Option(prompt, ''), ...options.map(([id, text]) => new Option(text, id)));
    select.value = options.some(([id]) => String(id) === String(selected)) ? selected : '';
    select.disabled = options.length === 0;
}

function programDetails(program) {
    const level = program.study_level === 'Not specified' ? '' : program.study_level;
    return [level, program.campus].filter(Boolean);
}

function updateSummary(choice) {
    document.getElementById('selection-empty').hidden = Boolean(choice);
    document.getElementById('selection-details').hidden = !choice;
    if (!choice) return;
    document.getElementById('summary-program').textContent = choice.title;
    document.getElementById('summary-institution').textContent = institution.selectedOptions[0].textContent;
    document.getElementById('summary-country').textContent = country.value;
    document.getElementById('summary-specialization-row').hidden = !specialization.value;
    document.getElementById('summary-specialization').textContent = specialization.value;
}

function updateSpecializations(selected = '') {
    const choice = programs.find(item => String(item.id) === program.value);
    const options = choice?.specializations.split(/\s*;\s*/).filter(Boolean) ?? [];
    setOptions(specialization, 'Choose a specialization', options.map(value => [value, value]), selected);
    specializationLabel.hidden = options.length === 0;
    submit.disabled = !choice;
    updateSummary(choice);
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
            [item.id, [item.title, ...programDetails(item)].join(' · ')]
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

function clearResults() {
    resultList.replaceChildren();
    resultList.hidden = true;
    searchStatus.textContent = '';
}

async function selectResult(item) {
    clearResults();
    search.value = item.title;
    country.value = item.country;
    updateInstitutions(item.institution_id);
    await loadPrograms(item.id);
    if (String(item.id) === program.value) program.focus();
}

async function searchPrograms(query) {
    const request = new AbortController();
    searchRequest = request;
    searchStatus.textContent = 'Searching programs…';
    try {
        const response = await fetch('edu-mandate.php?search=' + encodeURIComponent(query), {signal: request.signal});
        if (!response.ok) throw new Error();
        const results = await response.json();
        if (request.signal.aborted) return;
        for (const item of results) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'program-result';
            const title = document.createElement('strong');
            title.textContent = item.title;
            const details = document.createElement('span');
            details.textContent = [item.institution, item.country, ...programDetails(item)].join(' · ');
            button.append(title, details);
            button.addEventListener('click', () => selectResult(item));
            const row = document.createElement('li');
            row.append(button);
            resultList.append(row);
        }
        resultList.hidden = results.length === 0;
        searchStatus.textContent = results.length === 18 ? 'Showing up to 18 matches. Add a keyword to narrow the results.'
            : results.length ? results.length + ' matching programs' : 'No programs match your search.';
    } catch {
        if (!request.signal.aborted) searchStatus.textContent = 'Search is unavailable. You can choose from the lists below.';
    }
}

search.addEventListener('input', () => {
    clearTimeout(searchTimer);
    searchRequest?.abort();
    clearResults();
    const query = search.value.trim();
    if (query.length >= 2) searchTimer = setTimeout(() => searchPrograms(query), 220);
});
search.addEventListener('keydown', event => {
    if (event.key === 'ArrowDown' && !resultList.hidden) {
        event.preventDefault();
        resultList.querySelector('button')?.focus();
    }
});
document.querySelector('.catalog-search').addEventListener('keydown', event => {
    if (event.key !== 'Escape') return;
    clearTimeout(searchTimer);
    searchRequest?.abort();
    clearResults();
    search.focus();
});
country.addEventListener('change', () => { updateInstitutions(); loadPrograms(); });
institution.addEventListener('change', () => loadPrograms());
program.addEventListener('change', () => updateSpecializations());
specialization.addEventListener('change', () => updateSummary(programs.find(item => String(item.id) === program.value)));
document.querySelectorAll('input[type="file"]').forEach(field => {
    field.addEventListener('change', () => {
        const oversize = [...field.files].some(file => file.size > 8 * 1024 * 1024);
        field.setCustomValidity(oversize ? 'Each document must be 8 MB or less.' : '');
        if (oversize) field.reportValidity();
    });
});
updateInstitutions(initial.institution);
loadPrograms(initial.program, initial.specialization);
