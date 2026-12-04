"use client";

import { useState } from "react";
import { Eye, EyeOff, UserPlus, Wand2 } from "lucide-react";
import { useApiMutation, useLookups, useMe } from "@/lib/api/hooks";
import { can, PRIVILEGED_ROLES, ROLE_LABELS } from "@/lib/rbac";
import type { RoleKey } from "@/lib/types";
import { Button, Dialog, Field, InlineError, Input, Select } from "@/components/ui";
import { useToast } from "@/components/ui/toast";
import { CredentialsPanel, generatePassword } from "./Credentials";

export interface CreatedAccount {
  employee?: { id: string; displayName: string } | null;
  user: { id: string; email: string; displayName: string; status: string; roles: RoleKey[] };
  password: string;
  signInUrl: string;
}

/** "Add employee": an administrator creates the person's login and shares the credentials with them. */
export function InviteButton({ label = "Add employee" }: { label?: string } = {}) {
  const me = useMe();
  const [open, setOpen] = useState(false);
  if (!can(me.data, "user.invite") && !me.data?.roles.includes("OWNER")) return null;
  return (
    <>
      <Button icon={<UserPlus className="h-4 w-4" />} onClick={() => setOpen(true)}>{label}</Button>
      <InviteDialog open={open} onClose={() => setOpen(false)} />
    </>
  );
}

export const AddEmployeeButton = InviteButton;

/** Create a login (POST /accounts), then show the sign-in details once. */
export function InviteDialog({ open, onClose }: { open: boolean; onClose: () => void }) {
  const me = useMe();
  const lookups = useLookups();
  const toast = useToast();
  const empty = { displayName: "", email: "", role: "EMPLOYEE" as RoleKey, teamId: "", title: "", password: "" };
  const [f, setF] = useState(empty);
  const [showPassword, setShowPassword] = useState(false);
  const [created, setCreated] = useState<CreatedAccount | null>(null);
  const m = useApiMutation<CreatedAccount>("POST", "/accounts", {
    invalidate: ["/invitations", "/employees", "/lookups", "/users", "/role-assignments", "/teams"],
    onSuccess: (acc) => {
      toast({ tone: "success", title: "Login created", body: `${acc.user.displayName} can sign in now.` });
      setF(empty);
      setShowPassword(false);
      setCreated(acc);
    },
  });
  const close = () => {
    setCreated(null);
    setF(empty);
    setShowPassword(false);
    m.reset();
    onClose();
  };

  if (created) {
    return (
      <Dialog open={open} onClose={close} title="Login created" description={`Share these sign-in details with ${created.user.displayName}.`} footer={<Button onClick={close}>Done</Button>}>
        <CredentialsPanel signInUrl={created.signInUrl} email={created.user.email} password={created.password} idPrefix="acc" />
      </Dialog>
    );
  }

  const isOwner = me.data?.roles.includes("OWNER");
  const roles = (Object.keys(ROLE_LABELS) as RoleKey[]).filter((r) => isOwner || !(r === "OWNER" || PRIVILEGED_ROLES.includes(r)));
  const fe = m.error?.body.fieldErrors ?? {};
  const submit = () =>
    m.mutate({
      body: {
        displayName: f.displayName.trim(),
        email: f.email.trim(),
        role: f.role,
        teamId: f.teamId || undefined,
        title: f.title.trim() || undefined,
        password: f.password || undefined,
      },
    });
  return (
    <Dialog
      open={open}
      onClose={close}
      title="Add employee"
      description="Creates the person's login straight away. You'll get their sign-in details to share with them; they change the password after their first sign-in."
      footer={<><Button variant="outline" onClick={close}>Cancel</Button><Button loading={m.isPending} onClick={submit}>Create login</Button></>}
    >
      <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); submit(); }}>
        <Field label="Full name" htmlFor="acc-name" required error={fe.displayName}>
          <Input id="acc-name" value={f.displayName} onChange={(e) => setF({ ...f, displayName: e.target.value })} invalid={!!fe.displayName} autoComplete="off" />
        </Field>
        <Field label="Work email" htmlFor="acc-email" required error={fe.email}>
          <Input id="acc-email" type="email" value={f.email} onChange={(e) => setF({ ...f, email: e.target.value })} invalid={!!fe.email} autoComplete="off" />
        </Field>
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Role" htmlFor="acc-role" required error={fe.role} hint={!isOwner ? "Only the owner can create privileged roles." : undefined}>
            <Select id="acc-role" value={f.role} onChange={(e) => setF({ ...f, role: e.target.value as RoleKey })}>
              {roles.map((r) => <option key={r} value={r}>{ROLE_LABELS[r]}</option>)}
            </Select>
          </Field>
          <Field label="Team" htmlFor="acc-team" error={fe.teamId}>
            <Select id="acc-team" value={f.teamId} onChange={(e) => setF({ ...f, teamId: e.target.value })}>
              <option value="">No team</option>
              {lookups.data?.teams.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
            </Select>
          </Field>
        </div>
        <Field label="Job title" htmlFor="acc-title" error={fe.title}>
          <Input id="acc-title" value={f.title} onChange={(e) => setF({ ...f, title: e.target.value })} autoComplete="off" />
        </Field>
        <Field label="Password" htmlFor="acc-password" error={fe.password} hint="Leave empty to generate a strong one. At least 12 characters.">
          <div className="flex gap-2">
            <Input
              id="acc-password"
              type={showPassword ? "text" : "password"}
              value={f.password}
              onChange={(e) => setF({ ...f, password: e.target.value })}
              invalid={!!fe.password}
              autoComplete="new-password"
              placeholder="Generated automatically"
              className="font-mono"
            />
            <Button
              variant="outline"
              size="icon"
              onClick={() => setShowPassword((s) => !s)}
              icon={showPassword ? <EyeOff className="h-4 w-4" /> : <Eye className="h-4 w-4" />}
              aria-label={showPassword ? "Hide password" : "Show password"}
            />
            <Button variant="outline" icon={<Wand2 className="h-4 w-4" />} onClick={() => { setF({ ...f, password: generatePassword() }); setShowPassword(true); }}>
              Generate
            </Button>
          </div>
        </Field>
        {m.error && !Object.keys(fe).length && <InlineError message={m.error.body.message} />}
        <button type="submit" hidden />
      </form>
    </Dialog>
  );
}
