/**
 * SEOsonar on a Next front — one file, no dependency (SEOsonar 0.47.0 and later).
 *
 * WordPress (with the plugin SEOsonar and its Headless module switched on) knows the SEO of every
 * page. This file is how a Next front asks for it and does its half of the work:
 *
 *   seoMeta(path)              the title, tags and structured data of a page
 *   toMetadata(meta)           the same, as the object Next's generateMetadata() returns
 *   jsonLd(meta)               the structured data, ready for <script type="application/ld+json">
 *   seoRedirect(path, search)  what the redirections of SEOsonar say of an address
 *   reportNotFound(path)       tells SEOsonar an address was not found (its 404 list)
 *   signed(header, body)       checks a message really comes from your WordPress
 *
 * Settings, in the environment of the front (.env), never in the code:
 *
 *   SEOSONAR_WP_URL   address of WordPress, such as https://admin.example.com
 *   SEOSONAR_SECRET   the secret shown once by SEOsonar → Headless → "Link with the front"
 *
 * Without SEOSONAR_WP_URL nothing is asked and every function answers "nothing": a front never
 * shows the tags of another site by mistake. Without SEOSONAR_SECRET, reading still works; the
 * refresh message and the 404 reports are refused.
 *
 * In WordPress, "Public REST Route" must be on (SEOsonar → Headless), so the front can read.
 */
import { createHmac, timingSafeEqual } from "node:crypto";
import type { Metadata } from "next";

const WP = (process.env.SEOSONAR_WP_URL || process.env.NXP_WP_URL || process.env.NEXT_PUBLIC_WP_URL || "").replace(/\/+$/, "");
const SECRET = process.env.SEOSONAR_SECRET || "";
const API = WP ? `${WP}/wp-json/seosonar/v1` : "";

/** Cache tags of what is read from WordPress. The refresh route clears them. */
export const TAGS = { meta: "seosonar-meta", files: "seosonar-files" } as const;

/** The cache tag of one page. */
export function pageTag(path: string): string {
  return `seosonar:${path.split("?")[0].replace(/\/+$/, "") || "/"}`;
}

type Tag = Record<string, unknown>;

export type SeoMeta = {
  /** 200 when WordPress has the page, 404 when it does not. */
  status: number;
  title: string;
  /** <meta> tags: { name | property, content }. */
  meta: Tag[];
  /** <link> tags: { rel, href, hreflang? }. */
  links: Tag[];
  /** Structured data blocks. */
  jsonld: unknown[];
  /** What the page is: kind, type, id, and for a part of a page (a variation, a filter page) more. */
  context: Record<string, unknown>;
  /** The way from the home page to this page, the home page first. Empty on the home page. */
  breadcrumbs: Crumb[];
};

export type Crumb = { name: string; url: string };

function crumbs(value: unknown): Crumb[] {
  if (!Array.isArray(value)) return [];
  const out: Crumb[] = [];
  for (const item of value) {
    if (item && typeof item === "object" && typeof (item as Crumb).name === "string" && (item as Crumb).name !== "") {
      out.push({ name: (item as Crumb).name, url: typeof (item as Crumb).url === "string" ? (item as Crumb).url : "" });
    }
  }
  return out;
}

function text(value: unknown): string {
  return typeof value === "string" ? value : "";
}

function list(value: unknown): Tag[] {
  return Array.isArray(value) ? (value.filter((item) => item && typeof item === "object") as Tag[]) : [];
}

/** A path of this site, as asked: starts with one slash, of a reasonable length. */
function sound(path: unknown): path is string {
  return typeof path === "string" && path.startsWith("/") && !path.startsWith("//") && path.length <= 2000;
}

/**
 * The SEO of a page, as SEOsonar gives it.
 *
 * @param path  Path of the page on the front, with its query when it has one ("/shirt/?color=red").
 * @param cache Seconds Next keeps the answer (300 by default). The refresh message clears it sooner.
 * @returns null when WordPress could not be asked or answered something unexpected.
 */
export async function seoMeta(path: string, cache = 300): Promise<SeoMeta | null> {
  if (!API || !sound(path)) return null;
  try {
    const res = await fetch(`${API}/meta?uri=${encodeURIComponent(path)}`, {
      next: { revalidate: cache, tags: [TAGS.meta, pageTag(path)] },
      headers: { Accept: "application/json" },
      signal: AbortSignal.timeout(8000),
    });
    if (!res.ok) return null;
    const json = (await res.json()) as Record<string, unknown>;
    if (!json || typeof json !== "object" || typeof json.status !== "number") return null;
    return {
      status: json.status,
      title: text(json.title),
      meta: list(json.meta),
      links: list(json.links),
      jsonld: Array.isArray(json.jsonld) ? json.jsonld : [],
      context: json.context && typeof json.context === "object" ? (json.context as Record<string, unknown>) : {},
      breadcrumbs: crumbs(json.breadcrumbs),
    };
  } catch {
    return null;
  }
}

function content(meta: SeoMeta, key: string): string {
  for (const tag of meta.meta) {
    if (tag.name === key || tag.property === key) return text(tag.content);
  }
  return "";
}

function href(meta: SeoMeta, rel: string): string {
  for (const tag of meta.links) {
    if (tag.rel === rel && !tag.hreflang) return text(tag.href);
  }
  return "";
}

/**
 * The answer of SEOsonar as Next's Metadata: title, description, robots, canonical, languages,
 * Open Graph and X cards. Use it in generateMetadata():
 *
 *     export async function generateMetadata({ params }) {
 *       const meta = await seoMeta("/" + (await params).slug + "/");
 *       return meta ? toMetadata(meta) : {};
 *     }
 */
export function toMetadata(meta: SeoMeta): Metadata {
  const robots = content(meta, "robots").toLowerCase();
  const languages: Record<string, string> = {};
  for (const tag of meta.links) {
    if (tag.rel === "alternate" && typeof tag.hreflang === "string" && text(tag.href)) languages[tag.hreflang] = text(tag.href);
  }
  const images = meta.meta.filter((tag) => tag.property === "og:image" && text(tag.content)).map((tag) => ({ url: text(tag.content) }));
  const canonical = href(meta, "canonical");
  const card = content(meta, "twitter:card");
  // Each family of social tags can be switched off in SEOsonar (1.0.14): a family is written here only when
  // SEOsonar sent it. Mind that Next itself makes an X card out of the Open Graph values whenever there are some.
  const hasOpenGraph = meta.meta.some((tag) => typeof tag.property === "string" && tag.property.startsWith("og:") && text(tag.content));
  // The two lines shown under a shared link (Slack reads "twitter:label1" and "twitter:data1"), when SEOsonar gives them.
  const lines: Record<string, string> = {};
  for (const tag of meta.meta) {
    if (typeof tag.name === "string" && /^twitter:(label|data)[12]$/.test(tag.name) && text(tag.content)) lines[tag.name] = text(tag.content);
  }

  const out: Metadata = {
    // absolute: SEOsonar already added the site name where the owner wants it.
    title: { absolute: meta.title },
    description: content(meta, "description") || undefined,
    alternates: { canonical: canonical || undefined, languages: Object.keys(languages).length ? languages : undefined },
    openGraph: hasOpenGraph
      ? {
          title: content(meta, "og:title") || undefined,
          description: content(meta, "og:description") || undefined,
          url: content(meta, "og:url") || undefined,
          siteName: content(meta, "og:site_name") || undefined,
          locale: content(meta, "og:locale") || undefined,
          images: images.length ? images : undefined,
        }
      : undefined,
    twitter: card
      ? {
          card: card === "summary" || card === "summary_large_image" ? card : undefined,
          title: content(meta, "twitter:title") || undefined,
          description: content(meta, "twitter:description") || undefined,
          images: content(meta, "twitter:image") ? [content(meta, "twitter:image")] : undefined,
        }
      : undefined,
    other: Object.keys(lines).length ? lines : undefined,
  };
  if (robots) {
    out.robots = {
      index: !robots.includes("noindex"),
      follow: !robots.includes("nofollow"),
      noarchive: robots.includes("noarchive") || undefined,
      nosnippet: robots.includes("nosnippet") || undefined,
      noimageindex: robots.includes("noimageindex") || undefined,
    };
  }
  return out;
}

/**
 * The structured data of a page as strings safe to print:
 *
 *     {jsonLd(meta).map((block, i) => (
 *       <script key={i} type="application/ld+json" dangerouslySetInnerHTML={{ __html: block }} />
 *     ))}
 */
export function jsonLd(meta: SeoMeta): string[] {
  // "<" is written as its escape: a text of the page can never close the script tag.
  return meta.jsonld.map((block) => JSON.stringify(block).replace(/</g, "\\u003c"));
}

export type Redirect = { code: number; location: string };

/**
 * What the redirections of SEOsonar say of an address: where to go (301, 302, 307, 308),
 * "gone for good" (410, location empty), or null for "nothing". WordPress itself decides, with
 * the same rules as on a WordPress front. Not cached here: see seosonar-proxy.ts, which only
 * asks for the addresses a rule could concern.
 */
export async function seoRedirect(pathname: string, search = ""): Promise<Redirect | null> {
  if (!API || !sound(pathname)) return null;
  try {
    const res = await fetch(`${API}/redirect?uri=${encodeURIComponent(pathname + (search || ""))}`, {
      cache: "no-store",
      headers: { Accept: "application/json" },
      signal: AbortSignal.timeout(4000),
    });
    if (!res.ok) return null;
    const json = (await res.json()) as Record<string, unknown>;
    if (!json || json.redirect !== true || typeof json.code !== "number") return null;
    if (json.code === 410) return { code: 410, location: "" };
    const location = text(json.location);
    if (![301, 302, 307, 308].includes(json.code) || !location) return null;
    return { code: json.code, location };
  } catch {
    return null;
  }
}

export type RedirectRule = { match: "exact" | "prefix" | "regex"; path: string; source: string };

/** The list of redirections, to know which addresses are worth asking about. */
export async function seoRedirectRules(): Promise<RedirectRule[] | null> {
  if (!API) return null;
  try {
    // Signed when the front is linked (SEOSONAR_SECRET): since SEOsonar 1.4.0 a linked site gives its list to its front only.
    const headers: Record<string, string> = { Accept: "application/json" };
    if (SECRET) headers["X-SEOsonar-Signature"] = sign("redirects");
    const res = await fetch(`${API}/redirects`, { cache: "no-store", headers, signal: AbortSignal.timeout(4000) });
    if (!res.ok) return null;
    const json = (await res.json()) as { redirects?: unknown };
    const out: RedirectRule[] = [];
    for (const rule of list(json?.redirects)) {
      const match = rule.match === "prefix" || rule.match === "regex" ? rule.match : "exact";
      out.push({ match, path: text(rule.path), source: text(rule.source) });
    }
    return out;
  } catch {
    return null;
  }
}

/** The signature of a message: "t=<seconds>,v1=<hmac-sha256 of 'seconds.body'>". */
export function sign(body: string, time = Math.floor(Date.now() / 1000)): string {
  return `t=${time},v1=${createHmac("sha256", SECRET).update(`${time}.${body}`).digest("hex")}`;
}

/** Whether a message was signed by your WordPress, less than five minutes ago. */
export function signed(header: string | null, body: string): boolean {
  if (!SECRET || !header) return false;
  const found = /^t=(\d{9,11}),v1=([a-f0-9]{64})$/.exec(header);
  if (!found) return false;
  const time = Number(found[1]);
  if (Math.abs(Math.floor(Date.now() / 1000) - time) > 300) return false;
  const want = Buffer.from(createHmac("sha256", SECRET).update(`${time}.${body}`).digest("hex"));
  const got = Buffer.from(found[2]);
  return want.length === got.length && timingSafeEqual(want, got);
}

/**
 * Tells SEOsonar that an address was not found on the front, for its 404 list
 * (SEOsonar → Tools → Redirections). Never throws and never slows the page: call it
 * without awaiting from your not-found page.
 */
export async function reportNotFound(path: string): Promise<void> {
  if (!API || !SECRET || !sound(path)) return;
  const body = JSON.stringify({ path: path.split("?")[0] });
  try {
    await fetch(`${API}/not-found`, {
      method: "POST",
      cache: "no-store",
      headers: { "Content-Type": "application/json", "X-SEOsonar-Signature": sign(body) },
      body,
      signal: AbortSignal.timeout(3000),
    });
  } catch {
    /* A report that does not arrive changes nothing for the visitor. */
  }
}
