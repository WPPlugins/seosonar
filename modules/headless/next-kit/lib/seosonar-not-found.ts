/**
 * Reporting a page that was not found, from app/not-found.tsx:
 *
 *     import { reportThisNotFound } from "../lib/seosonar-not-found";
 *
 *     export default async function NotFound() {
 *       await reportThisNotFound();
 *       return <h1>Page not found</h1>;
 *     }
 *
 * The path comes from the header the proxy sets (withSeosonarPath). Without the proxy, or
 * without SEOSONAR_SECRET, nothing is reported and nothing breaks.
 */
import { headers } from "next/headers";
import { reportNotFound } from "./seosonar";
import { PATH_HEADER } from "./seosonar-proxy";

export async function reportThisNotFound(): Promise<void> {
  try {
    const path = (await headers()).get(PATH_HEADER) || "";
    // Not awaited longer than it takes to send: reportNotFound gives up after three seconds.
    if (path) await reportNotFound(path);
  } catch {
    /* Never in the way of the page. */
  }
}
