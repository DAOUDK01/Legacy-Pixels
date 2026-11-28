import { dirname } from "node:path";
import { fileURLToPath } from "node:url";

const isDev = process.env.NODE_ENV !== "production";

/** Origin of the NestJS API, when configured, so the browser may call it (section 25: CSP). */
function apiOrigin() {
  try {
    return process.env.NEXT_PUBLIC_API_BASE_URL ? new URL(process.env.NEXT_PUBLIC_API_BASE_URL).origin : "";
  } catch {
    return "";
  }
}

/**
 * Content-Security-Policy. 'unsafe-inline' for scripts covers Next.js's inline bootstrap and the
 * pre-paint theme script; 'unsafe-eval' is only needed by the dev server's hot reload.
 * Uploaded media is never rendered as active content (object-src 'none', no frames).
 */
const csp = [
  "default-src 'self'",
  `script-src 'self' 'unsafe-inline'${isDev ? " 'unsafe-eval'" : ""}`,
  "style-src 'self' 'unsafe-inline'",
  "img-src 'self' data: blob:",
  "font-src 'self' data:",
  `connect-src 'self'${apiOrigin() ? " " + apiOrigin() : ""}${isDev ? " ws: wss:" : ""}`,
  "media-src 'self' blob:",
  "object-src 'none'",
  "frame-src 'none'",
  "frame-ancestors 'none'",
  "base-uri 'self'",
  "form-action 'self'",
  ...(isDev ? [] : ["upgrade-insecure-requests"]),
].join("; ");

/** @type {import('next').NextConfig} */
const securityHeaders = [
  { key: "Content-Security-Policy", value: csp },
  { key: "Strict-Transport-Security", value: "max-age=63072000; includeSubDomains" },
  { key: "X-Content-Type-Options", value: "nosniff" },
  { key: "X-Frame-Options", value: "DENY" },
  { key: "Referrer-Policy", value: "strict-origin-when-cross-origin" },
  { key: "Permissions-Policy", value: "camera=(), microphone=(), geolocation=()" },
];

/**
 * STATIC_EXPORT=1 builds plain files for Apache/cPanel hosting (no Node.js server): `out/`.
 * Security headers and the /v1 proxy are then provided by public/.htaccess instead.
 */
const isStaticExport = process.env.STATIC_EXPORT === "1";

/** Optional sub-folder the portal is served from, e.g. PORTAL_BASE_PATH=/portal (legacypixels.net/portal). */
const basePath = (process.env.PORTAL_BASE_PATH ?? "").replace(/\/+$/, "");

const nextConfig = {
  reactStrictMode: true,
  ...(basePath ? { basePath } : {}),
  env: { NEXT_PUBLIC_BASE_PATH: basePath },
  ...(isStaticExport ? { output: "export", trailingSlash: true, images: { unoptimized: true } } : {}),
  poweredByHeader: false,
  // This app is self-contained in apps/portal; don't infer the monorepo root from the root lockfile.
  outputFileTracingRoot: dirname(fileURLToPath(import.meta.url)),
  ...(isStaticExport ? {} : { headers, rewrites }),
};

async function headers() {
    return [{ source: "/:path*", headers: securityHeaders }];
}

  /**
   * Browser -> Next.js -> API (specification section 2). When API_PROXY_TARGET is set, /v1 is proxied
   * to the Laravel API so the session cookie stays first-party and no CORS is needed.
   */
async function rewrites() {
    const target = (process.env.API_PROXY_TARGET ?? "").replace(/\/$/, "");
    return target ? [{ source: "/v1/:path*", destination: `${target}/v1/:path*` }] : [];
}

export default nextConfig;
