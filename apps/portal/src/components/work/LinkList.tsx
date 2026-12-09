"use client";

import { ExternalLink, Link2, Trash2 } from "lucide-react";
import type { SubmissionLink } from "@/lib/types";
import { Button } from "@/components/ui";

function host(url: string): string {
  try {
    return new URL(url).hostname.replace(/^www\./, "");
  } catch {
    return url;
  }
}

/** Links attached to a submission. They always open in a new tab without access to the portal window. */
export function LinkList({ links, onRemove }: { links?: SubmissionLink[]; onRemove?: (id: string) => void }) {
  if (!links?.length) return null;
  return (
    <ul className="divide-y divide-slate-100 rounded-lg border border-slate-200 dark:divide-slate-800 dark:border-slate-800">
      {links.map((l) => (
        <li key={l.id} className="flex items-center gap-3 px-3 py-2 text-sm">
          <Link2 className="h-4 w-4 shrink-0 text-slate-400" aria-hidden />
          <a href={l.url} target="_blank" rel="noopener noreferrer nofollow" className="min-w-0 flex-1 truncate text-blue-700 hover:underline dark:text-blue-400" title={l.url}>
            {l.label || l.url}
            {l.label && <span className="ml-2 text-xs text-slate-500">{host(l.url)}</span>}
          </a>
          <ExternalLink className="h-3.5 w-3.5 shrink-0 text-slate-400" aria-hidden />
          {onRemove && (
            <Button variant="ghost" size="sm" aria-label={`Remove link ${l.label || l.url}`} icon={<Trash2 className="h-4 w-4" />} onClick={() => onRemove(l.id)} />
          )}
        </li>
      ))}
    </ul>
  );
}
