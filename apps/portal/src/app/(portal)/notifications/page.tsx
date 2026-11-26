"use client";

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { BellOff, CheckCheck, Moon, ShieldCheck } from "lucide-react";
import { useApiMutation, useApiQuery, usePagedQuery } from "@/lib/api/hooks";
import type { Notification, NotificationKind, NotificationPreferences } from "@/lib/types";
import { fmtDateTime, relativeTime } from "@/lib/time";
import {
  Button, Card, CardBody, CardHeader, Checkbox, Field, InlineError, Input, LoadMore, Notice, PageHeader, QueryState, Tabs, cn,
} from "@/components/ui";
import { useToast } from "@/components/ui/toast";
import { humanize } from "@/components/domain";

type Tab = "all" | "unread" | "preferences";

export default function NotificationsPage() {
  const [tab, setTab] = useState<Tab>("all");
  const unread = useApiQuery<{ unread: number }>("/notifications", { unread: "true" });
  const readAll = useApiMutation("POST", "/notifications/read-all", { invalidate: ["/notifications"] });

  return (
    <>
      <PageHeader
        title="Notifications"
        description="Reading a notification never approves the request it refers to. Links recheck your permissions when opened."
        actions={tab !== "preferences" && <Button variant="outline" icon={<CheckCheck className="h-4 w-4" />} loading={readAll.isPending} onClick={() => readAll.mutate()}>Mark all read</Button>}
      />
      <Card>
        <Tabs
          className="px-3"
          value={tab}
          onChange={setTab}
          tabs={[{ value: "all", label: "All" }, { value: "unread", label: "Unread", count: unread.data?.unread }, { value: "preferences", label: "Preferences" }]}
        />
        {tab === "preferences" ? <PreferencesPanel /> : <NotificationList unreadOnly={tab === "unread"} />}
      </Card>
    </>
  );
}

function NotificationList({ unreadOnly }: { unreadOnly: boolean }) {
  const router = useRouter();
  const q = usePagedQuery<Notification, { unread: number }>("/notifications", unreadOnly ? { unread: "true" } : {}, 20);
  const read = useApiMutation("POST", "/notifications/x/read", { invalidate: ["/notifications"] });
  return (
    <>
      <QueryState query={q} empty={(d) => d.items.length === 0} emptyTitle={unreadOnly ? "You're all caught up" : "No notifications"}>
        {(d) => (
          <ul className="divide-y divide-slate-100 dark:divide-slate-800">
            {d.items.map((n) => (
              <li key={n.id} className={cn("flex flex-wrap items-start gap-3 px-5 py-4", !n.readAt && "bg-brand-50/40 dark:bg-brand-950/20")}>
                <span className={cn("mt-1.5 h-2 w-2 shrink-0 rounded-full", n.readAt ? "bg-slate-200" : "bg-brand-600")} aria-label={n.readAt ? "Read" : "Unread"} />
                <div className="min-w-0 flex-1 basis-48">
                  <p className="flex flex-wrap items-center gap-2 text-sm font-medium">
                    {n.mandatory && <ShieldCheck className="h-4 w-4 text-amber-600" aria-label="Mandatory notice" />}
                    {n.title}
                    <span className="text-xs font-normal text-slate-400">{humanize(n.kind)}</span>
                  </p>
                  <p className="text-sm text-slate-600 dark:text-slate-400">{n.body}</p>
                  <p className="mt-1 text-xs text-slate-400" title={fmtDateTime(n.createdAt)}>{relativeTime(n.createdAt)}</p>
                </div>
                <div className="flex shrink-0 gap-2">
                  {n.href && (
                    <Button size="sm" variant="outline" onClick={async () => { await read.mutateAsync({ path: `/notifications/${n.id}/read` }); router.push(n.href!); }}>Open</Button>
                  )}
                  {!n.readAt && <Button size="sm" variant="ghost" onClick={() => read.mutate({ path: `/notifications/${n.id}/read` })}>Mark read</Button>}
                </div>
              </li>
            ))}
          </ul>
        )}
      </QueryState>
      <LoadMore hasMore={q.hasMore} loading={q.loadingMore} onClick={q.loadMore} />
    </>
  );
}

const ORDINARY: { kind: NotificationKind; label: string; hint: string }[] = [
  { kind: "ASSIGNMENT", label: "Assignments", hint: "New tasks and review requests" },
  { kind: "DUE_REMINDER", label: "Due reminders", hint: "Upcoming and overdue deadlines" },
  { kind: "REVISION", label: "Revision requests", hint: "Feedback on your submissions" },
  { kind: "REVIEW_APPROVED", label: "Approvals", hint: "Your work was approved" },
  { kind: "LEAVE_DECISION", label: "Leave decisions", hint: "Leave requests you made or need to act on" },
  { kind: "CORRECTION", label: "Attendance corrections", hint: "Correction requests and decisions" },
  { kind: "PAYROLL_PUBLISHED", label: "Payroll", hint: "Payslips published and runs to review" },
  { kind: "ASSET_ACTION", label: "Assets", hint: "Equipment issued, return requests" },
];

function PreferencesPanel() {
  const toast = useToast();
  const q = useApiQuery<{ preferences: NotificationPreferences; mandatoryKinds: NotificationKind[]; timezone: string; heldCount: number }>("/me/notification-preferences");
  const save = useApiMutation<{ preferences: NotificationPreferences }>("PUT", "/me/notification-preferences", {
    invalidate: ["/me/notification-preferences", "/notifications"],
    onSuccess: () => toast({ tone: "success", title: "Notification preferences saved" }),
  });
  const [p, setP] = useState<NotificationPreferences | null>(null);
  useEffect(() => {
    if (q.data) setP(q.data.preferences);
  }, [q.data]);

  const fieldErrors = save.error?.body.fieldErrors ?? {};
  return (
    <QueryState query={q}>
      {(d) =>
        p && (
          <div className="space-y-6 p-5">
            <Notice tone="slate" icon={<ShieldCheck className="h-4 w-4" />} title="Always on">
              Security, policy acknowledgement and sync-failure notices are mandatory and can't be muted or delayed.
            </Notice>

            <Card>
              <CardHeader title="What to notify me about" description="Turning a type off stops new in-app notices of that type. It doesn't hide requests waiting for you." />
              <CardBody className="grid gap-4 sm:grid-cols-2">
                {ORDINARY.map((o) => (
                  <Checkbox
                    key={o.kind}
                    label={o.label}
                    description={o.hint}
                    checked={!p.muted.includes(o.kind)}
                    onChange={(on) => setP({ ...p, muted: on ? p.muted.filter((k) => k !== o.kind) : [...p.muted, o.kind] })}
                  />
                ))}
              </CardBody>
            </Card>

            <Card>
              <CardHeader title="Quiet hours" description={`Ordinary notices that arrive during quiet hours are held until they end. Times are in ${d.timezone}.`} />
              <CardBody className="space-y-4">
                <Checkbox label="Hold ordinary notices during quiet hours" checked={p.quietHours.enabled} onChange={(v) => setP({ ...p, quietHours: { ...p.quietHours, enabled: v } })} />
                <div className="grid max-w-md grid-cols-2 gap-4">
                  <Field label="From" htmlFor="qh-start" error={fieldErrors.start}>
                    <Input id="qh-start" type="time" value={p.quietHours.start} disabled={!p.quietHours.enabled} onChange={(e) => setP({ ...p, quietHours: { ...p.quietHours, start: e.target.value } })} />
                  </Field>
                  <Field label="Until" htmlFor="qh-end" error={fieldErrors.end}>
                    <Input id="qh-end" type="time" value={p.quietHours.end} disabled={!p.quietHours.enabled} onChange={(e) => setP({ ...p, quietHours: { ...p.quietHours, end: e.target.value } })} />
                  </Field>
                </div>
                {d.heldCount > 0 && (
                  <p className="flex items-center gap-1.5 text-xs text-slate-500"><Moon className="h-3.5 w-3.5" /> {d.heldCount} notice(s) are being held until quiet hours end.</p>
                )}
              </CardBody>
            </Card>

            <Card>
              <CardHeader title="Email" description="Optional transactional email. Emails never include salaries, screenshots or private leave notes — they link to the portal, which checks your access again." />
              <CardBody>
                <Checkbox label="Also email me ordinary notices" checked={p.email} onChange={(v) => setP({ ...p, email: v })} />
              </CardBody>
            </Card>

            {save.error && !save.error.body.fieldErrors && <InlineError message={save.error.body.message} />}
            <div className="flex flex-wrap justify-end gap-2">
              <Button variant="outline" icon={<BellOff className="h-4 w-4" />} onClick={() => setP(d.preferences)}>Discard changes</Button>
              <Button loading={save.isPending} onClick={() => save.mutate({ body: p })}>Save preferences</Button>
            </div>
          </div>
        )
      }
    </QueryState>
  );
}
