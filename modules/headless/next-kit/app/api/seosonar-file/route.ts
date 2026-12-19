/**
 * SEOsonar files, served on the front at their own address (the proxy rewrites those addresses here):
 * robots.txt, llms.txt, llms-full.txt, humans.txt, the IndexNow key file — whatever SEOsonar lists
 * at /wp-json/seosonar/v1/files. /sitemap.xml answers with a 301 to the sitemap robots.txt declares.
 * A file SEOsonar does not list is a plain 404: nothing is made up here.
 */
import { NextRequest } from "next/server";
import { TAGS } from "../../../lib/seosonar";

/** Address of WordPress, from the settings of the front (see lib/seosonar.ts). Empty: no file is served. */
const WP_URL = (process.env.SEOSONAR_WP_URL || process.env.NXP_WP_URL || process.env.NEXT_PUBLIC_WP_URL || "").replace(/\/+$/, "");

type SeoFile = { name: string; paths: string[]; content: string };

/** Cache tag of the list (5 minutes; SEOsonar makes its files again a few minutes after a change). */
const TAG = TAGS.files;

async function files(): Promise<SeoFile[]> {
  if (!WP_URL) return [];
  try {
    const res = await fetch(`${WP_URL}/wp-json/seosonar/v1/files`, {
      next: { revalidate: 300, tags: [TAG] },
      headers: { Accept: "application/json" },
      signal: AbortSignal.timeout(8000),
    });
    if (!res.ok) return [];
    const json = (await res.json()) as { files?: unknown };
    const list = Array.isArray(json?.files) ? json.files : [];
    // A malformed entry is skipped, never served.
    return list.filter(
      (f): f is SeoFile =>
        !!f && typeof f === "object" &&
        typeof (f as SeoFile).name === "string" &&
        Array.isArray((f as SeoFile).paths) &&
        typeof (f as SeoFile).content === "string",
    );
  } catch {
    return [];
  }
}

function missing(): Response {
  return new Response("Not found\n", {
    status: 404,
    headers: { "Content-Type": "text/plain; charset=utf-8", "Cache-Control": "public, max-age=60", "X-Robots-Tag": "noindex" },
  });
}

/** The host the visitor asked for (behind nginx: the forwarded one). */
function askedHost(req: NextRequest): string {
  return (req.headers.get("x-forwarded-host") || req.headers.get("host") || "").split(",")[0].trim().toLowerCase();
}

export async function GET(req: NextRequest): Promise<Response> {
  // proxy.ts rewrites the file addresses here: the address asked for is kept in the request
  // (Next gives the route the original URL). Called by its own name, there is nothing to serve.
  const path = req.nextUrl.pathname;
  if (path.startsWith("/api/")) return missing();
  if (!/^\/[A-Za-z0-9._-]{1,100}$/.test(path)) return missing();
  const list = await files();

  // /sitemap.xml → the sitemap index SEOsonar declares in robots.txt, on this same site only.
  if (path === "/sitemap.xml") {
    const robots = list.find((f) => f.paths.includes("/robots.txt"));
    const line = robots?.content.match(/^Sitemap:\s*(\S+)\s*$/im);
    if (line) {
      try {
        const to = new URL(line[1]);
        if (to.protocol === "https:" && to.host.toLowerCase() === askedHost(req) && to.pathname !== "/sitemap.xml") {
          return new Response(null, { status: 301, headers: { Location: to.toString(), "Cache-Control": "public, max-age=3600" } });
        }
      } catch {
        // Not an address: no redirection.
      }
    }
    return missing();
  }

  const file = list.find((f) => f.paths.includes(path));
  if (!file) return missing();
  const headers: Record<string, string> = {
    "Content-Type": "text/plain; charset=utf-8",
    "Cache-Control": "public, max-age=300",
    "X-Content-Type-Options": "nosniff",
  };
  // robots.txt is read by crawlers as it is; the other files are not pages to show in search results.
  if (file.name !== "robots") headers["X-Robots-Tag"] = "noindex";
  return new Response(file.content, { status: 200, headers });
}
