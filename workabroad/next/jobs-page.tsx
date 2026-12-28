import type { Metadata } from "next";
import { Footer } from "@/components/Footer";
import { Header } from "@/components/Header";
import { OfferCatalog, type PublicOffer } from "@/components/OfferCatalog";
import { money } from "@/lib/format";
import { listJobs } from "@/lib/jobs";
import data from "@/lib/public-work-offers.json";

export const metadata: Metadata = { title: "Work Abroad Offers" };

type Params = Record<string, string | string[] | undefined>;

export default async function JobsPage({ searchParams }: { searchParams: Promise<Params> }) {
  const params = await searchParams;
  const scalar = (value: Params[string]) => typeof value === "string" ? value : "";
  const initial = {
    q: scalar(params.q),
    destination: scalar(params.destination),
    sector: scalar(params.sector),
    level: scalar(params.level),
  };
  let existing: PublicOffer[] = [];
  let offline = false;
  try {
    existing = (await listJobs({})).map(job => ({
      id: job.slug,
      title: job.title,
      country: job.destination_country || job.destination_name || job.location,
      destination: job.destination_slug || job.destination_country || job.location,
      location: job.location,
      summary: job.summary,
      pay: money(job.salary_min, job.salary_max, job.salary_currency),
      route: job.visa_sponsored ? "Visa sponsorship advertised" : "Local hire",
      sector: job.sector,
      level: job.experience_level,
      featured: Boolean(job.is_featured),
      detailUrl: `/jobs/${job.slug}`,
      applyUrl: `/apply/${job.slug}`,
    }));
  } catch {
    offline = true;
  }
  const serbiaJobs = "serbia-warehouse-worker";
  const serbiaWarehouse = existing.find(job => job.id === serbiaJobs);
  const promotions = data.promotion.map(offer => offer.id === "rs-warehouse-worker" && serbiaWarehouse ? {
    ...offer,
    applyUrl: serbiaWarehouse.applyUrl,
    sector: serbiaWarehouse.sector,
    level: serbiaWarehouse.level,
  } : offer);
  return (
    <>
      <Header />
      <OfferCatalog offers={[...promotions, ...existing.filter(job => job.id !== serbiaJobs), ...data.other]}
        initial={initial} offline={offline} />
      <Footer />
    </>
  );
}
