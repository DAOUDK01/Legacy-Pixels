"use client";

import { useState } from "react";
import { Check, Copy, UserPlus } from "lucide-react";
import { useApiMutation, useLookups, useMe } from "@/lib/api/hooks";
import { can, PRIVILEGED_ROLES, ROLE_LABELS } from "@/lib/rbac";
import type { RoleKey } from "@/lib/types";
import { Button, Dialog, Field, InlineError, Input, Notice, Select } from "@/components/ui";
import { useToast } from "@/components/ui/toast";

export function InviteButton({ label = "Add employee" }: { label?: string } = {}) {
  const me = useMe();
  const [open, setOpen] = useState(false);
  if (!can(me.data, "user.invite")) return null;
  return (
    <>
      <Button icon={<UserPlus className="h-4 w-4" />} onClick={() => setOpen(true)}>{label}</Button>
      <InviteDialog open={open} onClose={() => setOpen(false)} />
    </>
  );
}

export function InviteDialog({ open, onClose }: { open: boolean; onClose: () => void }) {
  const me = useMe();
  const lookups = useLookups();
  const toast = useToast();
  const [email, setEmail] = useState("");
  const [role, setRole] = useState<RoleKey>("EMPLOYEE");
  const [teamId, setTeamId] = useState("");
  const [created, setCreated] = useState<{ email: string; url: string } | null>(null);
  const [copied, setCopied] = useState(false);
  const m = useApiMutation<{ email: string; inviteUrl?: string }>("POST", "/invitations", {
    invalidate: ["/invitations", "/employees", "/lookups"],
    onSuccess: (inv) => {
      toast({ tone: "success", title: "Invitation created", body: `${inv.email} has 7 days to accept. Links are single use.` });
      setEmail("");
      if (inv.inviteUrl) setCreated({ email: inv.email, url: inv.inviteUrl });
      else onClose();
    },
  });
  const close = () => {
    setCreated(null);
    setCopied(false);
    m.reset();
    onClose();
  };
  const copy = async () => {
    try {
      await navigator.clipboard.writeText(created!.url);
      setCopied(true);
    } catch {
      (document.getElementById("inv-link") as HTMLInputElement | null)?.select();
    }
  };

  if (created) {
    return (
      <Dialog open={open} onClose={close} title="Share the invitation link" description={`Send this link to ${created.email} by email, WhatsApp or any channel you trust.`} footer={<Button onClick={close}>Done</Button>}>
        <div className="space-y-4">
          <Field label="Invitation link" htmlFor="inv-link">
            <div className="flex gap-2">
              <Input id="inv-link" value={created.url} readOnly onFocus={(e) => e.currentTarget.select()} className="font-mono text-xs" />
              <Button variant="outline" icon={copied ? <Check className="h-4 w-4" /> : <Copy className="h-4 w-4" />} onClick={copy}>{copied ? "Copied" : "Copy"}</Button>
            </div>
          </Field>
          <Notice tone="amber" title="Shown only once">
            The link lets its holder create this account, works once and expires in 7 days. Copy it now; if it is lost, revoke the invitation and invite again.
          </Notice>
        </div>
      </Dialog>
    );
  }
  const isOwner = me.data?.roles.includes("OWNER");
  const roles = (Object.keys(ROLE_LABELS) as RoleKey[]).filter((r) => isOwner || !(r === "OWNER" || PRIVILEGED_ROLES.includes(r)));
  const fe = m.error?.body.fieldErrors ?? {};
  return (
    <Dialog
      open={open}
      onClose={close}
      title="Invite to Legacy Pixels"
      description="Invitations are tied to an approved organization and role. You get a single-use link to share with the person."
      footer={<><Button variant="outline" onClick={close}>Cancel</Button><Button loading={m.isPending} onClick={() => m.mutate({ body: { email, role, teamId: teamId || undefined } })}>Create invitation</Button></>}
    >
      <div className="space-y-4">
        <Field label="Work email" htmlFor="inv-email" required error={fe.email}>
          <Input id="inv-email" type="email" value={email} onChange={(e) => setEmail(e.target.value)} invalid={!!fe.email} autoComplete="off" />
        </Field>
        <Field label="Role" htmlFor="inv-role" required error={fe.role} hint={!isOwner ? "Only the owner can invite privileged roles." : undefined}>
          <Select id="inv-role" value={role} onChange={(e) => setRole(e.target.value as RoleKey)}>
            {roles.map((r) => <option key={r} value={r}>{ROLE_LABELS[r]}</option>)}
          </Select>
        </Field>
        <Field label="Team" htmlFor="inv-team">
          <Select id="inv-team" value={teamId} onChange={(e) => setTeamId(e.target.value)}>
            <option value="">No team</option>
            {lookups.data?.teams.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
          </Select>
        </Field>
        {m.error && !Object.keys(fe).length && <InlineError message={m.error.body.message} />}
      </div>
    </Dialog>
  );
}
