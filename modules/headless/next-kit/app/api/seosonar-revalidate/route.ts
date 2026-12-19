/**
 * The refresh route of the front. SEOsonar posts here right after something changed in WordPress
 * (SEOsonar → Headless → "Link with the front": Refresh Address = https://your-front/api/seosonar-revalidate).
 *
 * Every message must be signed with SEOSONAR_SECRET, less than five minutes ago: anything else is
 * refused with 401 and nothing is cleared. The message names what to read again:
 *
 *   { all: true }                      every page
 *   { paths: ["/shirt/", "/shop/"] }   these pages
 *   { files: true }                    robots.txt, llms.txt, the sitemap address…
 *   { test: true }                     nothing: the "Send a test message" button
 */
import { revalidatePath, revalidateTag } from "next/cache";
import { NextRequest } from "next/server";
import { TAGS, pageTag, signed } from "../../../lib/seosonar";

export const dynamic = "force-dynamic";

function json(status: number, data: Record<string, unknown>): Response {
  return new Response(JSON.stringify(data), { status, headers: { "Content-Type": "application/json", "Cache-Control": "no-store" } });
}

// Best-effort guards. A serverless deployment may run several instances, so these
// limit abuse per instance; they are a safety net on top of the signed, time-boxed message.
const LIMIT = 20000; // Largest signed body accepted, in bytes.
const WINDOW = 300; // Seconds a signature is remembered — the same span it stays valid.
const RATE_MAX = 60; // Most messages accepted per RATE_WINDOW, per instance.
const RATE_WINDOW = 60; // Seconds.
const seen = new Map<string, number>(); // signature -> epoch second it may be forgotten.
let hits: number[] = []; // Epoch seconds of recently accepted messages.

function prune(now: number): void {
  for (const [sig, exp] of seen) {
    if (exp <= now) seen.delete(sig);
  }
  hits = hits.filter((t) => now - t < RATE_WINDOW);
}

export async function POST(req: NextRequest): Promise<Response> {
  const now = Math.floor(Date.now() / 1000);
  prune(now);

  // Refuse an oversized body before buffering it, when its length is declared.
  if (Number(req.headers.get("content-length") || "0") > LIMIT) return json(413, { ok: false });
  if (hits.length >= RATE_MAX) return json(429, { ok: false });

  const sig = req.headers.get("x-seosonar-signature");
  const body = await req.text();
  if (body.length > LIMIT || !signed(sig, body)) return json(401, { ok: false });

  // A signed message is honoured once: a duplicate delivery clears nothing.
  if (sig) {
    if (seen.has(sig)) return json(200, { ok: true, duplicate: true });
    seen.set(sig, now + WINDOW);
  }
  hits.push(now);

  let message: Record<string, unknown>;
  try {
    message = JSON.parse(body) as Record<string, unknown>;
  } catch {
    return json(400, { ok: false });
  }
  if (!message || typeof message !== "object") return json(400, { ok: false });
  if (message.test === true) return json(200, { ok: true, test: true });

  let cleared = 0;
  if (message.all === true) {
    revalidateTag(TAGS.meta, "max");
    revalidatePath("/", "layout");
    cleared++;
  } else if (Array.isArray(message.paths)) {
    for (const path of message.paths.slice(0, 100)) {
      if (typeof path !== "string" || !path.startsWith("/") || path.startsWith("//") || path.length > 400) continue;
      revalidateTag(pageTag(path), "max");
      revalidatePath(path);
      // The same page with and without its last slash.
      revalidatePath(path.endsWith("/") && path !== "/" ? path.slice(0, -1) : path + "/");
      cleared++;
    }
  }
  if (message.files === true) {
    revalidateTag(TAGS.files, "max");
    cleared++;
  }
  // Redirections live in the proxy, which reads them again by itself within a minute.
  return json(200, { ok: true, cleared });
}
