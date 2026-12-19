# SEOsonar Next kit 1.2.0 — how to connect a Next.js front

For a site whose pages are drawn by Next.js, with WordPress and the plugin SEOsonar behind.
Needs SEOsonar 0.47.0 or later and Next 15 or 16 (App Router).

WordPress cannot print tags into a page it does not draw. This kit is the front's half of the work:
with it, your Next pages carry the titles, descriptions, canonicals and structured data you set in
SEOsonar, your redirections work, and a change in WordPress shows on the front at once.

Plan 30 minutes. You need access to the code of the front and to its `.env` file.

## What is in the kit

| File | What it does |
| --- | --- |
| `lib/seosonar.ts` | Asks SEOsonar for the title, tags and structured data of a page, and turns them into Next's `Metadata`. |
| `lib/seosonar-proxy.ts` | Applies the redirections of SEOsonar and serves its files (robots.txt, llms.txt, sitemap.xml…). |
| `lib/seosonar-not-found.ts` | Reports the addresses visitors did not find, for SEOsonar's 404 list. |
| `lib/seosonar-filter-pages.ts` | Reads the filter pages of a WooCommerce shop (optional). |
| `app/api/seosonar-revalidate/route.ts` | Receives "this changed" from WordPress and clears the front's cache at once. |
| `app/api/seosonar-file/route.ts` | Serves the files of SEOsonar. |
| `proxy.example.ts` | An example of `proxy.ts`. |

The kit has no dependency: nothing to install with npm.

---

## Step 1 — In WordPress: switch the Headless module on

1. **SEOsonar → Dashboard**: switch on the module **Headless**.
2. **SEOsonar → Headless**, card "Public address": fill **Front Site URL** with the address of your
   front, such as `https://www.example.com`.
3. Card "REST route": switch on **Public REST Route**. Your front reads the tags through it.
4. Card "Addresses", **Trailing Slash**: choose "keep" when your `next.config` has
   `trailingSlash: true`, "remove" otherwise. Canonicals and sitemaps then match your real addresses.
5. Save.

**Check:** open `https://your-wordpress/wp-json/seosonar/v1/meta?uri=/` in a browser. You must see
the title and the tags of your home page, as text.

## Step 2 — Copy the kit into the front

Extract the zip at the root of your Next project. It adds `lib/seosonar*.ts`, two routes under
`app/api/`, `proxy.example.ts` and this guide. It replaces none of your files.

If your project keeps its code under `src/`, move `lib` and `app/api/seosonar-*` under `src/` too.

**Check:** your project now has `lib/seosonar.ts` and `app/api/seosonar-revalidate/route.ts`, and
your own files are as they were.

## Step 3 — Give the front its two settings

In the `.env` file of the front (never in the code, never in a repository):

    SEOSONAR_WP_URL=https://admin.example.com
    SEOSONAR_SECRET=

`SEOSONAR_WP_URL` is the address of WordPress. The screen SEOsonar → Headless shows the exact line
to copy. `SEOSONAR_SECRET` stays empty until step 6.

**Check:** the address has no slash at its end and no space around the equals sign, and opening it
in a browser shows your WordPress, not your front.

## Step 4 — Print the tags on your pages

In each page (or once, in a catch-all page), ask SEOsonar for the path the visitor sees:

    import { seoMeta, toMetadata, jsonLd } from "@/lib/seosonar";

    export async function generateMetadata({ params }) {
      const meta = await seoMeta("/" + (await params).slug + "/");
      return meta && meta.status === 200 ? toMetadata(meta) : {};
    }

    export default async function Page({ params }) {
      const meta = await seoMeta("/" + (await params).slug + "/");
      return (
        <main>
          {/* your page */}
          {meta && jsonLd(meta).map((block, i) => (
            <script key={i} type="application/ld+json" dangerouslySetInnerHTML={{ __html: block }} />
          ))}
        </main>
      );
    }

Three rules:

- Give `seoMeta()` the path **as the visitor sees it**, with its query when it has one. A variation
  (`/shirt/?attribute_pa_color=red`) and a filter page then get their own tags.
- Calling `seoMeta()` twice for one page costs one request: Next remembers the answer.
- Remove the title and description your pages wrote by hand, or you will have them twice.

**Check:** build and start the front, open a page, and look at the source: the `<title>` must be the
SEO title you set in SEOsonar for that page.

## Step 5 — Redirections and files

Copy `proxy.example.ts` to `proxy.ts` at the root of the project (Next 16). If you already have a
proxy, add its two calls to yours:

    const answer = await seosonarProxy(req);   // first
    if (answer) return answer;
    // … your own rules …
    return withSeosonarPath(req);              // instead of NextResponse.next()

On Next 15, the file is `middleware.ts` and the function is named `middleware`.

**Check:** make a redirection in SEOsonar → Tools → Redirections, wait one minute, and open the old
address on the front: you must land on the new one. Then open `/robots.txt` on the front.

## Step 6 — The link with the front: refresh and 404 reports

1. In WordPress, **SEOsonar → Headless**, card "Link with the front": tick **Make a secret when I
   save**, and fill **Refresh Address of the Front** with `https://your-front/api/seosonar-revalidate`
   (add a last slash when your front uses `trailingSlash: true`). Save.
2. The secret is shown **once**. Copy it into the `.env` of the front: `SEOSONAR_SECRET=…`.
3. Rebuild and restart the front.
4. Back in WordPress, click **Send a test message**. It must answer "The front answered: the link works."
5. For the 404 reports, in `app/not-found.tsx`:

        import { reportThisNotFound } from "@/lib/seosonar-not-found";

        export default async function NotFound() {
          await reportThisNotFound();
          return <h1>Page not found</h1>;
        }

**Check:** change the SEO title of a page in WordPress and reload that page on the front: the new
title is there at once. Open an address that does not exist on the front, then look at
SEOsonar → Tools → Redirections: it is in the list of addresses not found.

---

## When something does not work

| What you see | Why, and what to do |
| --- | --- |
| The front shows no tags at all | `SEOSONAR_WP_URL` is missing or wrong, or "Public REST Route" is off. Open the address of step 1's check. |
| The tags are those of another page | You gave `seoMeta()` a path that is not the one the visitor sees. |
| The canonical points to the WordPress domain | "Front Site URL" is empty in SEOsonar → Headless. |
| "Send a test message" says 401 | The secret of the front is not the one of WordPress. Make a new secret, copy it, restart the front. |
| It says 308 or 301 | Write the refresh address exactly as the front serves it, with or without its last slash. |
| It says 403, or 0 with "could not connect" | A firewall, Cloudflare or a password in front of the front stops WordPress. Let the refresh address through. |
| A change shows only after a few minutes | The link is not set up (step 6), or the front was not restarted after the secret was added. |
| A new redirection does nothing | Wait one minute: the proxy reads the list again every minute. Check that your `proxy.ts` matcher covers the address. |
| The 404 list stays empty | `reportThisNotFound()` is not in `app/not-found.tsx`, the proxy does not call `withSeosonarPath()`, or the secret is missing. |

## Good to know

- **Tags and search engines.** Next sends the tags of a dynamic page in the `<head>` to search engines,
  and may send them a moment later to a browser. To have them in the `<head>` for everyone, set
  `htmlLimitedBots: /.*/` in `next.config`.
- **The secret signs every message, both ways.** A message with no signature, a wrong one or one older
  than five minutes is refused. Making a new secret in WordPress cuts the old one at once.
- **Without `SEOSONAR_WP_URL`** nothing is asked and nothing is shown: a front never prints the tags of
  another site by mistake.
- **When WordPress is down**, the front keeps the tags it has and the redirections it knows.

## Breadcrumbs

The answer for a page carries its trail, worked out in WordPress (Settings, Breadcrumbs): `meta.breadcrumbs`,
a list of `{ name, url }` with the home page first and the page itself last. It is empty on the home page.
Its data for search engines is already in `jsonld`; this list is for you to draw the visible trail, in the
look of your front:

```tsx
const meta = await seoMeta(path);
const trail = meta?.breadcrumbs ?? [];

{trail.length > 1 && (
  <nav aria-label="Breadcrumb">
    <ol>
      {trail.map((crumb, i) => (
        <li key={i}>
          {i < trail.length - 1 && crumb.url ? <a href={crumb.url}>{crumb.name}</a> : <span aria-current="page">{crumb.name}</span>}
        </li>
      ))}
    </ol>
  </nav>
)}
```

The addresses are those of your front. Names are plain text: print them as text, as above.

## Other fronts (Nuxt, Astro, an app)

The same routes of WordPress serve any front; only this kit is written for Next:

| Route | What it gives |
| --- | --- |
| `GET /wp-json/seosonar/v1/meta?uri=/path/` | Title, meta tags, links and structured data of a page. |
| `GET /wp-json/seosonar/v1/redirect?uri=/path/` | What the redirections say of an address. |
| `GET /wp-json/seosonar/v1/redirects` | The addresses a redirection concerns, to know which ones are worth asking about. On a site whose front is linked, the request is signed: the message signed is the word `redirects` (SEOsonar 1.4.0). |
| `GET /wp-json/seosonar/v1/files` | robots.txt, llms.txt and the other files, with their addresses. |
| `POST /wp-json/seosonar/v1/not-found` | Takes `{"path":"/x/"}`, signed. |

WordPress posts `{ "v":1, "all":bool, "files":bool, "redirects":bool, "paths":[…] }` to your refresh
address. Every signed message carries the header
`X-SEOsonar-Signature: t=<seconds>,v1=<HMAC-SHA256 of "seconds.body" with the secret, in hexadecimal>`.
