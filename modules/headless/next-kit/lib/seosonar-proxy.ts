/**
 * SEOsonar in the proxy (middleware) of a Next front: redirections, the files of SEOsonar,
 * and the path a not-found page needs to report. Call it first in your own proxy.ts:
 *
 *     import { NextRequest, NextResponse } from "next/server";
 *     import { seosonarProxy, withSeosonarPath, SEOSONAR_FILES } from "./lib/seosonar-proxy";
 *
 *     export async function proxy(req: NextRequest) {
 *       const answer = await seosonarProxy(req);      // a redirection, "gone", or one of SEOsonar's files
 *       if (answer) return answer;
 *       // … your own rules …
 *       return withSeosonarPath(req);                  // instead of NextResponse.next()
 *     }
 *
 * Next reads "config.matcher" as written in proxy.ts itself, so the addresses of the files are
 * listed there by hand (see proxy.example.ts).
 */
import { NextRequest, NextResponse } from "next/server";
import { seoRedirect, seoRedirectRules, type RedirectRule } from "./seosonar";

/** Addresses of the files SEOsonar hands to the front (the IndexNow key: 32 hexadecimal characters). */
export const SEOSONAR_FILES = /^\/(?:robots\.txt|llms\.txt|llms-full\.txt|humans\.txt|ads\.txt|sitemap\.xml|[a-f0-9]{32}\.txt)$/;

/** Header that carries the path asked to the pages (a not-found page cannot know it otherwise). */
export const PATH_HEADER = "x-seosonar-path";

/** Paths that are never pages: Next's own files, the API, and anything with a file extension. */
const NOT_A_PAGE = /^\/(?:_next\/|api\/|wp-json\/)|\.[a-z0-9]{2,5}$/i;

/** The list is read again after this long: a new redirection is live on the front within a minute. */
const LIST_LIFE = 60_000;
const ANSWER_LIFE = 60_000;
const MAX_ANSWERS = 2000;

let rules: RedirectRule[] | null = null;
let rulesAt = 0;
let reading: Promise<void> | null = null;
const answers = new Map<string, { at: number; value: Awaited<ReturnType<typeof seoRedirect>> }>();

function plain(path: string): string {
  let out = path;
  try {
    out = decodeURIComponent(path);
  } catch {
    /* kept as it came */
  }
  return (out.replace(/\/+$/, "") || "/").toLowerCase();
}

async function list(): Promise<RedirectRule[]> {
  const now = Date.now();
  if (rules && now - rulesAt < LIST_LIFE) return rules;
  if (!reading) {
    reading = seoRedirectRules()
      .then((fresh) => {
        // WordPress not answering keeps the list we had: redirections do not vanish with it.
        if (fresh) rules = fresh;
        rulesAt = Date.now();
      })
      .finally(() => {
        reading = null;
      });
  }
  // The first visitor waits for the list; later ones are served with the one in hand while it is read again.
  if (!rules) await reading;
  return rules || [];
}

/** Whether a rule of the list could concern a path. WordPress then gives the real answer. */
function concerned(all: RedirectRule[], pathname: string): boolean {
  const asked = plain(pathname);
  for (const rule of all) {
    if (rule.match === "regex") return true;
    const of = plain(rule.path || rule.source.split("?")[0]);
    if (rule.match === "exact" ? of === asked : asked === of || asked.startsWith(of.endsWith("/") ? of : of + "/") || asked.startsWith(of)) return true;
  }
  return false;
}

/**
 * The answer of SEOsonar for a request, or null when it has nothing to say:
 * a redirection (301, 302, 307, 308), "gone for good" (410), or one of its files.
 */
export async function seosonarProxy(req: NextRequest): Promise<NextResponse | null> {
  const { pathname, search } = req.nextUrl;

  if (SEOSONAR_FILES.test(pathname)) {
    // The route keeps the address the visitor asked for: Next hands it the original one.
    const url = req.nextUrl.clone();
    url.pathname = "/api/seosonar-file";
    url.search = "";
    return NextResponse.rewrite(url);
  }
  if ((req.method !== "GET" && req.method !== "HEAD") || NOT_A_PAGE.test(pathname)) return null;

  const all = await list();
  if (all.length === 0 || !concerned(all, pathname)) return null;

  const key = pathname + search;
  const now = Date.now();
  let hit = answers.get(key);
  if (!hit || now - hit.at > ANSWER_LIFE) {
    hit = { at: now, value: await seoRedirect(pathname, search) };
    if (answers.size >= MAX_ANSWERS) answers.clear();
    answers.set(key, hit);
  }
  const found = hit.value;
  if (!found) return null;
  if (found.code === 410) return new NextResponse("Gone\n", { status: 410, headers: { "Content-Type": "text/plain; charset=utf-8" } });

  // A path stays on the front's own domain; a whole address goes where the owner of the site wrote.
  // A local address has one slash first: "//host" or "/\\host" would be read as another site, and is refused.
  if (found.location.startsWith("//") || found.location.startsWith("/\\")) return null;
  const target = found.location.startsWith("/") ? new URL(found.location, req.nextUrl.origin) : new URL(found.location);
  if (target.protocol !== "https:" && target.protocol !== "http:") return null;
  return NextResponse.redirect(target, found.code);
}

/** NextResponse.next(), with the path asked handed to the pages (for reportNotFound). */
export function withSeosonarPath(req: NextRequest): NextResponse {
  const headers = new Headers(req.headers);
  headers.set(PATH_HEADER, req.nextUrl.pathname);
  return NextResponse.next({ request: { headers } });
}
