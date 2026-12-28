'use strict';

const filters = document.querySelector('.filters');
const search = document.getElementById('search');
const country = document.getElementById('country');
const promotion = document.getElementById('promotion');
const empty = document.getElementById('empty-results');
const results = document.getElementById('results-count');
const normalize = value => value.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase().trim();
const cards = [...document.querySelectorAll('.offer')].map(card => ({
    card,
    terms: normalize(card.textContent),
}));

function filterOffers() {
    const words = normalize(search.value).split(/\s+/).filter(Boolean);
    let count = 0;
    for (const {card, terms} of cards) {
        const visible = (!country.value || card.dataset.country === country.value)
            && (!promotion.checked || card.classList.contains('featured'))
            && words.every(word => terms.includes(word));
        card.hidden = !visible;
        count += Number(visible);
    }
    results.textContent = `${count} ${count === 1 ? 'offer' : 'offers'}`;
    empty.hidden = count !== 0;
}

filters.hidden = false;
filters.addEventListener('submit', event => event.preventDefault());
filters.addEventListener('input', filterOffers);
document.querySelector('[data-filter="promotion"]').addEventListener('click', () => {
    filters.reset();
    promotion.checked = true;
    filterOffers();
});
document.getElementById('clear').addEventListener('click', () => {
    filters.reset();
    filterOffers();
    search.focus();
});
