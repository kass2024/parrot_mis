"use client";

import { useMemo, useState } from "react";
import styles from "./offer-catalog.module.css";

export type Package = {
  type: string;
  total: number;
  installments: number[];
  benefits: string;
  eligibility: string;
};

export type PublicOffer = {
  id: string;
  country: string;
  destination: string;
  location: string;
  title: string;
  pay: string;
  summary: string;
  route: string;
  documents?: string;
  sector?: string;
  level?: string;
  detailUrl?: string;
  applyUrl?: string;
  promotion?: Package;
  featured?: boolean;
};

export type InitialFilters = { q?: string; destination?: string; sector?: string; level?: string };

const stages = ["Before lawful services begin", "After verified employment documents", "After visa approval"];
const normalize = (value: string) => value.normalize("NFD").replace(/\p{M}/gu, "").toLowerCase().trim();
const price = (amount: number) => `€${amount.toLocaleString("en-US")}`;

function Card({ offer }: { offer: PublicOffer }) {
  const promotion = offer.promotion;
  const contact = "mailto:infos@visaconsultantcanada.com?subject=" + encodeURIComponent(
    `Work Abroad inquiry: ${offer.title} – ${offer.country}`
  );
  return (
    <article id={offer.id} className={`${styles.offer} ${promotion ? styles.recent : ""}`}>
      <div className={styles.cardTop}>
        <p><strong>{offer.country}</strong>{offer.location && offer.country !== offer.location ? ` · ${offer.location}` : ""}</p>
        {promotion ? <span className={styles.badge}>New promotion</span> : null}
        {!promotion && offer.featured ? <span className={styles.badge}>Featured</span> : null}
      </div>
      <h2>{offer.title}</h2>
      <p className={styles.description}>{offer.summary}</p>
      <dl className={styles.facts}>
        <div><dt>Advertised pay</dt><dd>{offer.pay}</dd></div>
        <div><dt>Visa / permit</dt><dd>{offer.route}</dd></div>
        {offer.documents ? <div><dt>Document preparation</dt><dd>{offer.documents}</dd></div> : null}
        <div><dt>{promotion ? "Service fee cap" : "Service costs"}</dt>
          <dd>{promotion ? price(promotion.total) : "Request a written quote"}</dd></div>
      </dl>
      {offer.detailUrl && !promotion ? (
        <div className={styles.actions}>
          <a href={offer.detailUrl}>View offer details</a>
          <a className={styles.primary} href={offer.applyUrl}>Apply now</a>
        </div>
      ) : (
        <details>
          <summary>View offer details</summary>
          <div className={styles.details}>
            {promotion ? <>
              <p>{promotion.benefits} {promotion.eligibility}</p>
              <h3>Maximum installment amounts</h3>
              <dl className={styles.facts}>
                {promotion.installments.map((amount, index) => (
                  <div key={stages[index]}><dt>{stages[index]}</dt><dd>{price(amount)}</dd></div>
                ))}
              </dl>
              <p>These amounts apply to lawful, itemized services and permitted costs. Ask for written pricing before paying.</p>
            </> : <p>Ask about current vacancies, eligibility, paperwork and benefits. Request an itemized quote before paying.</p>}
            <div className={styles.actions}>
              {offer.applyUrl ? <a className={styles.primary} href={offer.applyUrl}>Apply now</a> : null}
              <a className={offer.applyUrl ? undefined : styles.primary} href={contact}>Ask about this role</a>
            </div>
          </div>
        </details>
      )}
    </article>
  );
}

export function OfferCatalog({ offers, initial, offline }: {
  offers: PublicOffer[];
  initial: InitialFilters;
  offline: boolean;
}) {
  const [q, setQuery] = useState(initial.q ?? "");
  const [destination, setDestination] = useState(initial.destination ?? "");
  const [level, setLevel] = useState(initial.level ?? "");
  const [sector, setSector] = useState(initial.sector ?? "");
  const [onlyNew, setOnlyNew] = useState(false);
  const destinations = useMemo(() => Array.from(new Map(offers.map(offer => [offer.destination, offer.country])).entries())
    .sort((a, b) => a[1].localeCompare(b[1])), [offers]);
  const sectors = Array.from(new Set(offers.flatMap(offer => offer.sector ? [offer.sector] : []))).sort();
  const words = normalize(q).split(/\s+/).filter(Boolean);
  const visible = offers.filter(offer => {
    if ((destination && offer.destination !== destination) || (sector && offer.sector !== sector)
      || (level && offer.level !== level) || (onlyNew && !offer.promotion)) return false;
    const searchable = normalize([offer.title, offer.country, offer.location, offer.sector, offer.summary].join(" "));
    return words.every(word => searchable.includes(word));
  });
  const reset = () => {
    setQuery(""); setDestination(""); setLevel(""); setSector(""); setOnlyNew(false);
  };

  return (
    <main className={styles.catalog}>
      <section className={styles.hero}>
        <div>
          <p className={styles.eyebrow}>International employment</p>
          <h1>Work abroad offers</h1>
          <p>Compare roles by destination, advertised pay, document timelines and service terms.</p>
        </div>
        <aside className={styles.callout}>
          <span className={styles.badge}>New promotion</span>
          <strong>Poland &amp; Serbia</strong>
          <p>Seasonal agriculture, warehousing, production, driving and welding.</p>
          <a href="#offers" onClick={() => { reset(); setOnlyNew(true); }}>Explore promotional jobs →</a>
        </aside>
      </section>
      <section id="offers" aria-labelledby="find-offer">
        <div className={styles.heading}>
          <h2 id="find-offer">Find an offer</h2>
          <p aria-live="polite">{visible.length} {visible.length === 1 ? "offer" : "offers"}</p>
        </div>
        <form className={styles.filters} onSubmit={event => event.preventDefault()}>
          <label>Search
            <input type="search" value={q} onChange={event => setQuery(event.target.value)} placeholder="Role, city or country" />
          </label>
          <label>Country
            <select value={destination} onChange={event => setDestination(event.target.value)}>
              <option value="">All destinations</option>
              {destinations.map(([slug, country]) => <option key={slug} value={slug}>{country}</option>)}
            </select>
          </label>
          <label>Sector
            <select value={sector} onChange={event => setSector(event.target.value)}>
              <option value="">All sectors</option>
              {sectors.map(item => <option key={item} value={item}>{item}</option>)}
            </select>
          </label>
          <label>Category
            <select value={level} onChange={event => setLevel(event.target.value)}>
              <option value="">All categories</option>
              <option>Skilled</option><option>Unskilled</option>
            </select>
          </label>
          <label className={styles.toggle}><input type="checkbox" checked={onlyNew}
            onChange={event => setOnlyNew(event.target.checked)} /> New promotion only</label>
        </form>
        {offline ? <p className={styles.notice}>Some existing vacancies are temporarily unavailable. You can still browse the promotion.</p> : null}
        {visible.length ? <div className={styles.grid}>{visible.map(offer => <Card key={offer.id} offer={offer} />)}</div>
          : <p className={styles.notice}>No matching offers. <button type="button" onClick={reset}>Clear filters</button></p>}
      </section>
      <section className={styles.guide} aria-labelledby="application-steps">
        <h2 id="application-steps">How to apply</h2>
        <ol>
          <li>Choose one role. Prepare your passport, CV, photo and relevant licences or qualifications for screening.</li>
          <li>Verify the written job terms, required permits and itemized service costs before paying or accepting an offer.</li>
          <li>Wait for work authorization. Document-preparation estimates are separate from visa decisions.</li>
        </ol>
        <p>For the promotion, the final installment is due only after visa approval. The agreement explains what is refundable and when.</p>
        <a href="mailto:infos@visaconsultantcanada.com">Contact Parrot Canada</a>
      </section>
    </main>
  );
}
