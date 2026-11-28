"use client";

import { useEffect, useState } from "react";
import { usePathname } from "next/navigation";
import { appPath } from "@/lib/api/transport";

/**
 * Placeholder used for dynamic segments in the static export (see generateStaticParams in the
 * dynamic route pages). The web server maps /tasks/<id>/ to the /tasks/_/ page, and this hook
 * reads the real id from the browser address instead.
 */
export const STATIC_PARAM = "_";

/**
 * Value of a dynamic URL segment, e.g. useRouteParam(1) on /tasks/abc/review returns "abc".
 * Works both with a Next.js server (the router knows the real path) and with the static export
 * (the page was generated for "_", so the browser location is used). Returns "" until known.
 */
export function useRouteParam(position: number): string {
  const pathname = usePathname() ?? "";
  const [browserPath, setBrowserPath] = useState<string | null>(null);

  useEffect(() => {
    setBrowserPath(appPath(window.location.pathname));
  }, [pathname]);

  const fromRouter = segment(pathname, position);
  if (fromRouter && fromRouter !== STATIC_PARAM) return fromRouter;
  const fromBrowser = browserPath ? segment(browserPath, position) : "";
  return fromBrowser === STATIC_PARAM ? "" : fromBrowser;
}

function segment(path: string, position: number): string {
  const parts = path.split("/").filter(Boolean);
  const value = parts[position];
  return value ? decodeURIComponent(value) : "";
}
