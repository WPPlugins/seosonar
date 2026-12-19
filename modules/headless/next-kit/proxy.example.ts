/**
 * Example proxy.ts for a Next front that uses SEOsonar. Copy it to the root of your project as
 * proxy.ts (Next 16; "middleware.ts" with "export function middleware" on Next 15 and earlier),
 * or add the two calls to the proxy you already have.
 */
import { NextRequest } from "next/server";
import { seosonarProxy, withSeosonarPath } from "./lib/seosonar-proxy";

export async function proxy(req: NextRequest) {
  // Redirections of SEOsonar, "gone for good", and its files (robots.txt, llms.txt, sitemap.xml…).
  const answer = await seosonarProxy(req);
  if (answer) return answer;

  // … your own rules here …

  // Every other request goes on, with its path handed to the pages (for the 404 reports).
  return withSeosonarPath(req);
}

export const config = {
  // Every page, and the files of SEOsonar; not Next's own files, the API or images.
  matcher: ["/((?!_next/|api/|.*\\.(?:png|jpg|jpeg|gif|webp|avif|svg|ico|css|js|map|woff2?)$).*)"],
};
