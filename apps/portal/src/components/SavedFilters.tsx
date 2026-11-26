"use client";

import { useEffect, useState } from "react";
import { Bookmark, X } from "lucide-react";
import { useMe } from "@/lib/api/hooks";
import { Button, Dialog, Field, Input } from "@/components/ui";

interface Saved<F> {
  name: string;
  filters: F;
}

/**
 * Named saved filters for a list (section 4). Stored per user and per list in this browser, so they
 * never carry another person's filters; the filters themselves hold no record data.
 */
export function SavedFilters<F extends Record<string, string>>({ listKey, current, onApply }: { listKey: string; current: F; onApply: (f: F) => void }) {
  const me = useMe();
  const key = me.data ? `lp.savedFilters.${me.data.user.id}.${listKey}` : null;
  const [saved, setSaved] = useState<Saved<F>[]>([]);
  const [naming, setNaming] = useState(false);
  const [name, setName] = useState("");

  useEffect(() => {
    if (!key) return;
    try {
      setSaved(JSON.parse(localStorage.getItem(key) ?? "[]"));
    } catch {
      setSaved([]);
    }
  }, [key]);

  const persist = (next: Saved<F>[]) => {
    setSaved(next);
    try {
      if (key) localStorage.setItem(key, JSON.stringify(next));
    } catch {
      /* storage unavailable: keep in memory */
    }
  };

  const hasFilters = Object.values(current).some((v) => v);

  return (
    <div className="flex flex-wrap items-center gap-2 border-b border-slate-100 px-5 py-2 text-xs dark:border-slate-800">
      {saved.length > 0 && <span className="text-slate-500">Saved:</span>}
      {saved.map((s) => (
        <span key={s.name} className="inline-flex items-center gap-1 rounded-full bg-slate-100 py-0.5 pl-2.5 pr-1 dark:bg-slate-800">
          <button className="font-medium text-slate-700 hover:underline dark:text-slate-200" onClick={() => onApply(s.filters)}>{s.name}</button>
          <button aria-label={`Delete saved filter ${s.name}`} className="rounded-full p-0.5 text-slate-400 hover:text-slate-700" onClick={() => persist(saved.filter((x) => x.name !== s.name))}>
            <X className="h-3 w-3" />
          </button>
        </span>
      ))}
      <Button size="sm" variant="ghost" icon={<Bookmark className="h-3.5 w-3.5" />} disabled={!hasFilters} onClick={() => { setName(""); setNaming(true); }} className="ml-auto">
        Save current filters
      </Button>
      <Dialog
        open={naming}
        onClose={() => setNaming(false)}
        title="Save filters"
        size="sm"
        footer={
          <>
            <Button variant="outline" onClick={() => setNaming(false)}>Cancel</Button>
            <Button
              disabled={!name.trim()}
              onClick={() => {
                persist([...saved.filter((s) => s.name !== name.trim()), { name: name.trim(), filters: current }]);
                setNaming(false);
              }}
            >
              Save
            </Button>
          </>
        }
      >
        <Field label="Name" htmlFor="sf-name" required>
          <Input id="sf-name" value={name} maxLength={40} onChange={(e) => setName(e.target.value)} autoFocus />
        </Field>
      </Dialog>
    </div>
  );
}
