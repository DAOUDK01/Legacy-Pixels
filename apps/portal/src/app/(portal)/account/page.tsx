"use client";

import { useState } from "react";
import { KeyRound } from "lucide-react";
import { useApiMutation, useMe } from "@/lib/api/hooks";
import { Button, Card, CardBody, CardHeader, DL, Field, InlineError, Input, Notice, PageHeader } from "@/components/ui";
import { useToast } from "@/components/ui/toast";
import { fmtDateTime } from "@/lib/time";

export default function AccountPage() {
  const me = useMe();
  const toast = useToast();
  const [current, setCurrent] = useState("");
  const [next, setNext] = useState("");
  const [confirm, setConfirm] = useState("");
  const change = useApiMutation("POST", "/auth/password", {
    // No invalidate list: every query refetches, including /me (clears the "change the password you were given" banner).
    onSuccess: () => {
      toast({ tone: "success", title: "Password changed", body: "Your other sessions were signed out." });
      setCurrent("");
      setNext("");
      setConfirm("");
    },
  });
  const mismatch = confirm.length > 0 && confirm !== next;
  const fieldErrors = change.error?.body.fieldErrors ?? {};
  const mustChange = !!me.data?.mustChangePassword;

  return (
    <>
      <PageHeader title="My account" description="Your sign-in details. Your profile and HR records are under People." />
      <div className="grid gap-6 lg:grid-cols-2">
        <Card>
          <CardHeader title="Account" />
          <CardBody>
            <DL
              items={[
                { label: "Email", value: me.data?.user.email ?? "—" },
                { label: "Name", value: me.data?.employee?.displayName ?? "—" },
                { label: "Session started", value: fmtDateTime(me.data?.authTime) },
                { label: "Session ends", value: fmtDateTime(me.data?.sessionExpiresAt) },
              ]}
            />
          </CardBody>
        </Card>
        <Card id="change-password" className={mustChange ? "ring-2 ring-amber-400 dark:ring-amber-500" : undefined}>
          <CardHeader title="Change password" description="At least 12 characters. Changing it signs out your other sessions." />
          <CardBody>
            {mustChange && (
              <div className="mb-4">
                <Notice tone="amber" title="Choose your own password">
                  You signed in with a password someone else gave you. Enter it as your current password and choose a new one only you know.
                </Notice>
              </div>
            )}
            <form
              className="space-y-4"
              onSubmit={(e) => {
                e.preventDefault();
                if (!mismatch) change.mutate({ body: { currentPassword: current, newPassword: next } });
              }}
            >
              <Field label="Current password" htmlFor="pw-current" required error={fieldErrors.currentPassword}>
                <Input id="pw-current" type="password" autoComplete="current-password" value={current} onChange={(e) => setCurrent(e.target.value)} />
              </Field>
              <Field label="New password" htmlFor="pw-new" required error={fieldErrors.newPassword}>
                <Input id="pw-new" type="password" autoComplete="new-password" minLength={12} value={next} onChange={(e) => setNext(e.target.value)} />
              </Field>
              <Field label="Confirm new password" htmlFor="pw-confirm" required error={mismatch ? "Passwords don't match." : undefined}>
                <Input id="pw-confirm" type="password" autoComplete="new-password" value={confirm} onChange={(e) => setConfirm(e.target.value)} />
              </Field>
              {change.error && !change.error.body.fieldErrors && <InlineError message={change.error.body.message} />}
              <Button type="submit" icon={<KeyRound className="h-4 w-4" />} loading={change.isPending} disabled={!current || next.length < 12 || mismatch}>
                Change password
              </Button>
            </form>
            {me.data && !me.data.user.mfaEnrolled && (
              <div className="mt-4">
                <Notice tone="slate">Accounts that sign in with Google Workspace manage their password with Google instead.</Notice>
              </div>
            )}
          </CardBody>
        </Card>
      </div>
    </>
  );
}
