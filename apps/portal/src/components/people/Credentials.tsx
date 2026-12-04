"use client";

import { useState } from "react";
import { Check, ClipboardCopy, Copy } from "lucide-react";
import { Button, Field, Input, Notice } from "@/components/ui";

/** Readable alphabet without 0/o, 1/l/i — same as the server's generated passwords. */
const ALPHABET = "abcdefghjkmnpqrstuvwxyz23456789";

/** A random readable password such as "k7mq-x3fbr-p9wte". */
export function generatePassword(): string {
  const bytes = new Uint32Array(14);
  crypto.getRandomValues(bytes);
  const chars = Array.from(bytes, (b) => ALPHABET[b % ALPHABET.length]).join("");
  return `${chars.slice(0, 4)}-${chars.slice(4, 9)}-${chars.slice(9, 14)}`;
}

/** The message an administrator sends to the employee with their sign-in details. */
export function credentialsMessage(c: { signInUrl: string; email: string; password: string }): string {
  return `Legacy Pixels Workforce Portal\nSign in: ${c.signInUrl}\nEmail: ${c.email}\nPassword: ${c.password}\nPlease change your password after signing in.`;
}

async function copyText(text: string, fallbackId?: string): Promise<boolean> {
  try {
    await navigator.clipboard.writeText(text);
    return true;
  } catch {
    if (fallbackId) (document.getElementById(fallbackId) as HTMLInputElement | null)?.select();
    return false;
  }
}

function CopyField({ id, label, value, mono }: { id: string; label: string; value: string; mono?: boolean }) {
  const [copied, setCopied] = useState(false);
  return (
    <Field label={label} htmlFor={id}>
      <div className="flex gap-2">
        <Input id={id} value={value} readOnly onFocus={(e) => e.currentTarget.select()} className={mono ? "font-mono text-sm" : undefined} />
        <Button
          variant="outline"
          icon={copied ? <Check className="h-4 w-4" /> : <Copy className="h-4 w-4" />}
          onClick={async () => setCopied(await copyText(value, id))}
          aria-label={`Copy ${label.toLowerCase()}`}
        >
          {copied ? "Copied" : "Copy"}
        </Button>
      </div>
    </Field>
  );
}

/** Sign-in link, email and password, each with Copy, plus "Copy all" and the shown-once warning. */
export function CredentialsPanel({ signInUrl, email, password, idPrefix = "cred" }: { signInUrl: string; email: string; password: string; idPrefix?: string }) {
  const [copiedAll, setCopiedAll] = useState(false);
  return (
    <div className="space-y-4">
      <CopyField id={`${idPrefix}-url`} label="Sign-in link" value={signInUrl} mono />
      <CopyField id={`${idPrefix}-email`} label="Email" value={email} />
      <CopyField id={`${idPrefix}-password`} label="Password" value={password} mono />
      <Button
        variant="outline"
        icon={copiedAll ? <Check className="h-4 w-4" /> : <ClipboardCopy className="h-4 w-4" />}
        onClick={async () => setCopiedAll(await copyText(credentialsMessage({ signInUrl, email, password })))}
      >
        {copiedAll ? "Copied" : "Copy all"}
      </Button>
      <Notice tone="amber" title="The password is shown only once">
        Copy it now and send it to the employee over a channel you trust. They will be asked to change it after signing in. If it is lost, reset the password.
      </Notice>
    </div>
  );
}
