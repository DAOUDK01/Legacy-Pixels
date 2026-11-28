"use client";

import { Suspense, useState } from "react";
import { useRouter, useSearchParams } from "next/navigation";
import { useQueryClient } from "@tanstack/react-query";
import { Hexagon, KeyRound, Lock, RotateCcw, ShieldCheck } from "lucide-react";
import { api, API_MODE, BASE_PATH, BASE_URL, errorMessage } from "@/lib/api/transport";
import { useApiQuery } from "@/lib/api/hooks";
import { Avatar, Badge, Button, Field, InlineError, Input, Notice } from "@/components/ui";
import { ROLE_LABELS } from "@/lib/rbac";
import type { RoleKey } from "@/lib/types";
import type { Persona } from "@/mock/handlers/identity";

export default function LoginPage() {
  return (
    <Suspense>
      <Login />
    </Suspense>
  );
}

const OIDC_ERRORS: Record<string, string> = {
  not_invited: "This Google account has not been invited to the portal. Ask an administrator for an invitation.",
  account_inactive: "This account is not active. Contact HR.",
  mfa_required: "Your role requires multi-factor authentication. Enable 2-Step Verification and sign in again.",
  wrong_domain: "Please sign in with your Legacy Pixels Workspace account.",
  email_not_verified: "Your identity provider has not verified this email address.",
  state_expired: "The sign-in attempt expired. Please try again.",
  sign_in_cancelled: "Sign-in was cancelled.",
  not_configured: "Single sign-on is not configured on the server yet.",
  provider_unavailable: "The identity provider could not be reached. Please try again shortly.",
};

function Login() {
  const router = useRouter();
  const params = useSearchParams();
  const qc = useQueryClient();
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  // The mock always offers personas; the real API only does when its development sign-in is enabled
  // (never in production), in which case this request simply fails and the identity provider is used.
  const personas = useApiQuery<Persona[]>("/auth/personas", undefined, { retry: false });
  const devPersonas = Array.isArray(personas.data) && personas.data.length > 0;
  const methods = useApiQuery<{ devLogin: boolean; passwordLogin: boolean; oidc: boolean }>(API_MODE === "http" ? "/auth/methods" : null, undefined, { retry: false });
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");

  const passwordSignIn = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy("password");
    setError(null);
    try {
      await api.post("/auth/password-login", { email: email.trim(), password });
      qc.clear();
      router.replace(next);
    } catch (err) {
      setError(errorMessage(err));
      setBusy(null);
    }
  };
  const oidcError = params.get("error");
  const next = params.get("next") && params.get("next")!.startsWith("/") ? params.get("next")! : "/";
  const reason = params.get("reason");
  const invite = API_MODE === "http" ? params.get("invite") : null;

  const signIn = async (userId: string) => {
    setBusy(userId);
    setError(null);
    try {
      await api.post("/auth/login", { userId });
      qc.clear();
      router.replace(next);
    } catch (e) {
      setError(errorMessage(e));
      setBusy(null);
    }
  };

  return (
    <div className="flex min-h-screen flex-col lg:flex-row">
      <section className="relative hidden flex-1 overflow-hidden bg-gradient-to-br from-brand-700 via-brand-800 to-violet-900 p-12 text-white lg:flex lg:flex-col lg:justify-between">
        <div className="flex items-center gap-3">
          <span className="flex h-10 w-10 items-center justify-center rounded-xl bg-white/15"><Hexagon className="h-5 w-5" /></span>
          <span className="text-lg font-semibold">Legacy Pixels</span>
        </div>
        <div className="max-w-md">
          <h1 className="text-3xl font-semibold leading-tight">One place for assigned work, reviewed deliverables, attendance and pay.</h1>
          <p className="mt-4 text-white/80">Tracking is transparent and employee-visible. You can always see what's collected, pause it, and dispute anything that looks wrong.</p>
        </div>
        <ul className="space-y-2 text-sm text-white/80">
          <li className="flex items-center gap-2"><ShieldCheck className="h-4 w-4" /> MFA required for owner, admin, HR and payroll roles</li>
          <li className="flex items-center gap-2"><Lock className="h-4 w-4" /> Sessions expire after 30 minutes idle or 12 hours</li>
        </ul>
        <div aria-hidden className="pointer-events-none absolute -bottom-24 -right-24 h-96 w-96 rounded-full bg-white/10 blur-3xl" />
      </section>

      <section className="flex flex-1 items-center justify-center bg-white px-4 py-10 dark:bg-slate-950 sm:px-8">
        <div className="w-full max-w-lg">
          <div className="mb-8 lg:hidden">
            <span className="inline-flex h-10 w-10 items-center justify-center rounded-xl bg-brand-600 text-white"><Hexagon className="h-5 w-5" /></span>
          </div>
          {invite ? <AcceptInvitation token={invite} /> : <>
          <h2 className="text-2xl font-semibold text-slate-900 dark:text-white">Sign in</h2>
          <p className="mt-1 text-sm text-slate-600 dark:text-slate-400">{methods.data?.passwordLogin && !methods.data.oidc ? "Use your Legacy Pixels portal account." : "Use your Legacy Pixels Google Workspace account."}</p>

          {reason === "idle" && <div className="mt-4"><Notice tone="amber">You were signed out after 30 minutes of inactivity.</Notice></div>}
          {error && <div className="mt-4"><InlineError message={error} /></div>}

          {oidcError && <div className="mt-4"><InlineError message={OIDC_ERRORS[oidcError] ?? "Sign-in could not be completed. Please try again."} /></div>}

          {API_MODE === "http" && methods.data?.passwordLogin && !devPersonas ? (
            <form onSubmit={passwordSignIn} className="mt-6 space-y-4" noValidate>
              <Field label="Email" htmlFor="login-email" required>
                <Input id="login-email" type="email" autoComplete="username" value={email} onChange={(e) => setEmail(e.target.value)} required />
              </Field>
              <Field label="Password" htmlFor="login-password" required>
                <Input id="login-password" type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} required />
              </Field>
              <Button type="submit" className="w-full" size="lg" loading={busy === "password"} disabled={!email.trim() || !password}>Sign in</Button>
              {methods.data.oidc && (
                <a href={`${BASE_URL}/auth/oidc/start?next=${encodeURIComponent(next)}`} className="flex h-11 w-full items-center justify-center gap-2 rounded-md border border-slate-300 bg-white text-sm font-medium text-slate-800 shadow-sm hover:bg-slate-50">
                  <KeyRound className="h-4 w-4" /> Continue with Google Workspace
                </a>
              )}
            </form>
          ) : API_MODE === "http" && !devPersonas ? (
            personas.isLoading || methods.isLoading ? <Button className="mt-6" variant="ghost" loading>Loading</Button> :
            <a href={`${BASE_URL}/auth/oidc/start?next=${encodeURIComponent(next)}`} className="mt-6 flex h-11 w-full items-center justify-center gap-2 rounded-md border border-slate-300 bg-white text-sm font-medium text-slate-800 shadow-sm hover:bg-slate-50">
              <KeyRound className="h-4 w-4" /> Continue with Google Workspace
            </a>
          ) : (
            <>
              <div className="mt-6">
                <Notice tone="blue" title={API_MODE === "http" ? "Development sign-in" : "Demo sign-in"}>
                  {API_MODE === "http"
                    ? "The API's development sign-in is enabled. Pick a person to sign in with their role and permissions."
                    : "The identity provider is simulated. Pick a person to see the portal with their role and permissions."}
                </Notice>
              </div>
              <ul className="mt-4 grid gap-2 sm:grid-cols-2">
                {personas.data?.map((p) => (
                  <li key={p.userId}>
                    <button
                      onClick={() => signIn(p.userId)}
                      disabled={!!busy}
                      className="flex w-full items-center gap-3 rounded-lg border border-slate-200 p-3 text-left transition hover:border-brand-400 hover:bg-brand-50/50 disabled:opacity-60 dark:border-slate-800 dark:hover:bg-slate-900"
                    >
                      <Avatar name={p.name} color={p.color} size={36} />
                      <span className="min-w-0 flex-1">
                        <span className="block truncate text-sm font-medium text-slate-900 dark:text-slate-100">{p.name}</span>
                        <span className="block truncate text-xs text-slate-500">{p.roles.filter((r) => r !== "Employee").join(", ") || "Employee"}</span>
                      </span>
                      {busy === p.userId ? <span className="text-xs text-slate-500">…</span> : p.mfa ? <Badge tone="green">MFA</Badge> : null}
                    </button>
                  </li>
                ))}
              </ul>
              {API_MODE === "mock" && <button
                onClick={async () => {
                  await api.post("/_mock/reset");
                  qc.clear();
                  personas.refetch();
                }}
                className="mt-6 inline-flex items-center gap-1.5 text-xs text-slate-500 hover:text-slate-800"
              >
                <RotateCcw className="h-3.5 w-3.5" /> Reset demo data
              </button>}
            </>
          )}
          </>}
          <p className="mt-8 text-xs text-slate-500">
            By signing in you acknowledge the <a className="underline" href={`${BASE_PATH}/privacy/`}>workforce privacy notice</a>. Monitoring only happens during sessions you start in the desktop agent.
          </p>
          {!personas.data && API_MODE === "mock" && <Button className="mt-4" variant="ghost" loading>Loading</Button>}
        </div>
      </section>
    </div>
  );
}

type InvitationInfo = { email: string; role: RoleKey; displayName: string; expiresAt: string };

/** Invitation link (…/login/?invite=…): the invitee confirms their name, chooses a password and is signed in. */
function AcceptInvitation({ token }: { token: string }) {
  const router = useRouter();
  const qc = useQueryClient();
  const info = useApiQuery<InvitationInfo>("/auth/invitation", { token }, { retry: false });
  const [name, setName] = useState<string | null>(null);
  const [password, setPassword] = useState("");
  const [confirm, setConfirm] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const tooShort = password.length > 0 && password.length < 12;
  const mismatch = confirm.length > 0 && confirm !== password;

  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      await api.post("/auth/accept-invitation", { token, password, displayName: (name ?? info.data?.displayName ?? "").trim() || undefined });
      qc.clear();
      router.replace("/");
    } catch (err) {
      setError(errorMessage(err));
      setBusy(false);
    }
  };

  return (
    <>
      <h2 className="text-2xl font-semibold text-slate-900 dark:text-white">Set up your account</h2>
      {info.isLoading ? (
        <Button className="mt-6" variant="ghost" loading>Loading</Button>
      ) : info.error || !info.data ? (
        <div className="mt-6 space-y-4">
          <InlineError message={info.error ? errorMessage(info.error) : "This invitation link is no longer valid."} />
          <p className="text-sm text-slate-600 dark:text-slate-400">Invitation links work once and expire after 7 days. Ask HR or an administrator for a new one, or sign in if you already set a password.</p>
          <Button variant="outline" onClick={() => router.replace("/login")}>Go to sign in</Button>
        </div>
      ) : (
        <form onSubmit={submit} className="mt-6 space-y-4" noValidate>
          <p className="text-sm text-slate-600 dark:text-slate-400">
            You were invited as <strong className="text-slate-900 dark:text-slate-100">{ROLE_LABELS[info.data.role] ?? info.data.role}</strong>. Choose a password to finish.
          </p>
          {error && <InlineError message={error} />}
          <Field label="Email" htmlFor="inv-email">
            <Input id="inv-email" type="email" autoComplete="username" value={info.data.email} readOnly />
          </Field>
          <Field label="Your name" htmlFor="inv-name" required>
            <Input id="inv-name" autoComplete="name" value={name ?? info.data.displayName} onChange={(e) => setName(e.target.value)} required />
          </Field>
          <Field label="Password" htmlFor="inv-password" required hint="At least 12 characters." error={tooShort ? "Use at least 12 characters." : undefined}>
            <Input id="inv-password" type="password" autoComplete="new-password" value={password} onChange={(e) => setPassword(e.target.value)} invalid={tooShort} required />
          </Field>
          <Field label="Confirm password" htmlFor="inv-confirm" required error={mismatch ? "Passwords do not match." : undefined}>
            <Input id="inv-confirm" type="password" autoComplete="new-password" value={confirm} onChange={(e) => setConfirm(e.target.value)} invalid={mismatch} required />
          </Field>
          <Button type="submit" className="w-full" size="lg" loading={busy} disabled={password.length < 12 || confirm !== password || !(name ?? info.data.displayName).trim()}>Create account and sign in</Button>
        </form>
      )}
    </>
  );
}
