"use client";

import { useState } from "react";
import { KeyRound } from "lucide-react";
import { useApiMutation, useMe } from "@/lib/api/hooks";
import { can, PRIVILEGED_ROLES } from "@/lib/rbac";
import type { RoleKey } from "@/lib/types";
import { Button, ConfirmDialog, Dialog } from "@/components/ui";
import { CredentialsPanel } from "./Credentials";

export interface ResetTarget {
  userId: string;
  name: string;
  email: string;
  roles: RoleKey[];
}

/** Whether the viewer may reset this account's password (mirrors POST /users/{id}/password). */
export function useCanResetPassword() {
  const me = useMe();
  return (target: { userId?: string; roles: RoleKey[]; status?: string }) => {
    if (!me.data || !target.userId || target.userId === me.data.user.id) return false;
    if (target.status && target.status === "INVITED") return false;
    const owner = me.data.roles.includes("OWNER");
    if (!owner && !can(me.data, "user.invite") && !can(me.data, "user.deactivate")) return false;
    return owner || !target.roles.some((r) => PRIVILEGED_ROLES.includes(r));
  };
}

/** Confirm, then set a new generated password and show it once. */
export function ResetPasswordDialog({ target, onClose }: { target: ResetTarget | null; onClose: () => void }) {
  const [result, setResult] = useState<{ email?: string; password: string; signInUrl: string } | null>(null);
  const m = useApiMutation<{ email?: string; password: string; signInUrl: string }>("POST", "/users/x/password", { invalidate: ["/users"], onSuccess: setResult });
  const close = () => {
    setResult(null);
    m.reset();
    onClose();
  };
  if (!target) return null;
  if (result) {
    return (
      <Dialog open onClose={close} title="Password reset" description={`Share the new sign-in details with ${target.name}.`} footer={<Button onClick={close}>Done</Button>}>
        <CredentialsPanel signInUrl={result.signInUrl} email={result.email ?? target.email} password={result.password} idPrefix="reset" />
      </Dialog>
    );
  }
  return (
    <ConfirmDialog
      open
      onClose={close}
      title={`Reset ${target.name}'s password?`}
      description="A new password is generated and shown to you once. Their current password stops working and they are signed out everywhere; they must change the new one after signing in."
      tone="danger"
      confirmLabel="Reset password"
      loading={m.isPending}
      error={m.error?.body.message}
      onConfirm={() => m.mutate({ path: `/users/${target.userId}/password`, body: {} })}
    />
  );
}

/** "Reset password" button + dialog, shown only when the viewer may reset this account. */
export function ResetPasswordButton({ target, size = "md", variant = "outline" }: { target: ResetTarget & { status?: string }; size?: "sm" | "md"; variant?: "outline" | "ghost" }) {
  const allowed = useCanResetPassword();
  const [open, setOpen] = useState(false);
  if (!allowed(target)) return null;
  return (
    <>
      <Button size={size} variant={variant} icon={size === "md" ? <KeyRound className="h-4 w-4" /> : undefined} onClick={() => setOpen(true)}>Reset password</Button>
      <ResetPasswordDialog target={open ? target : null} onClose={() => setOpen(false)} />
    </>
  );
}
