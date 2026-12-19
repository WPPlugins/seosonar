/**
 * SEOsonar filter pages on a Next front (SEOsonar 0.46.0 and later).
 *
 * A filter page is a product category with one or two filters chosen, that a rule of
 * SEOsonar → WooCommerce → Filter Pages turned into a page with a clean address:
 *
 *     /product-category/breakers/brand-schneider/
 *
 * WordPress knows which addresses are such pages. Your category route asks, and draws what it is told:
 *
 *     const page = await filterPage(path);
 *     if (page) {
 *       page.heading                  // the <h1>
 *       page.category, page.filters   // what to list: the products of this category with these values
 *       toMetadata(page.meta)         // for generateMetadata()
 *     }
 *
 * Nothing is guessed: an address SEOsonar does not name gives null. The front keeps its own way of
 * fetching and drawing products.
 */
import { seoMeta, type SeoMeta } from "./seosonar";

export type FilterValue = {
  /** The word of the address: "brand", "color". */
  key: string;
  /** The WordPress taxonomy: "product_brand", "pa_color". */
  taxonomy: string;
  id: number;
  slug: string;
  name: string;
};

export type FilterPage = {
  /** Product category number. */
  category: number;
  filters: FilterValue[];
  heading: string;
  /** How many published products the page lists. */
  products: number;
  /** The one address of the page, already on the front's domain. */
  canonical: string;
  /** The whole answer of SEOsonar, for toMetadata() and jsonLd(). */
  meta: SeoMeta;
};

function text(value: unknown): string {
  return typeof value === "string" ? value : "";
}

function whole(value: unknown): number {
  return typeof value === "number" && Number.isInteger(value) && value > 0 ? value : 0;
}

/** The filter page at a path of the front, or null when the path is not one. */
export async function filterPage(path: string, cache = 300): Promise<FilterPage | null> {
  const meta = await seoMeta(path.split("?")[0].split("#")[0], cache);
  if (!meta || meta.status !== 200) return null;
  const found = meta.context.filter_page as Record<string, unknown> | undefined;
  if (!found || typeof found !== "object" || !Array.isArray(found.filters)) return null;

  const filters: FilterValue[] = [];
  for (const raw of found.filters as Record<string, unknown>[]) {
    if (!raw || typeof raw !== "object") return null;
    const value: FilterValue = { key: text(raw.key), taxonomy: text(raw.taxonomy), id: whole(raw.id), slug: text(raw.slug), name: text(raw.name) };
    // A value that is not whole is no value: better no page than a wrong list of products.
    if (!value.key || !value.taxonomy || !value.id || !value.slug) return null;
    filters.push(value);
  }
  const category = whole(found.category);
  if (!category || filters.length === 0) return null;
  return { category, filters, heading: text(found.heading), products: whole(found.products), canonical: text(found.url), meta };
}

/**
 * The parameters WooCommerce's own listing uses for the filters of a page:
 * { filter_color: "red", filter_product_brand: "12" }.
 */
export function wooParams(page: FilterPage): Record<string, string> {
  const out: Record<string, string> = {};
  for (const value of page.filters) {
    if (value.taxonomy === "product_brand") out.filter_product_brand = String(value.id);
    else if (value.taxonomy.startsWith("pa_")) out[`filter_${value.taxonomy.slice(3)}`] = value.slug;
  }
  return out;
}
