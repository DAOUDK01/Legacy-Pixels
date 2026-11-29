"use client";

import { useState, type ReactNode } from "react";
import { Trash2 } from "lucide-react";
import { useApiMutation } from "@/lib/api/hooks";
import { Button, ConfirmDialog } from "@/components/ui";
import { useToast } from "@/components/ui/toast";

/**
 * Delete button + danger confirmation with an optional reason. Deletes are soft on the server
 * (`DELETE path` with `{reason?}` returning `{ok: true}`); the caller decides whether to show it
 * (permission check) and what to refresh.
 */
interface DeleteProps {
  path: string;
  /** Human name of the thing being deleted, e.g. `project "Alpha"`. */
  what: string;
  description?: ReactNode;
  invalidate: string[];
  onDeleted?: () => void;
  children?: ReactNode;
}

/** Controlled danger confirmation that sends `DELETE path` with an optional reason. */
export function DeleteDialog({ open, onClose, path, what, description, invalidate, onDeleted, children }: DeleteProps & { open: boolean; onClose: () => void }) {
  const toast = useToast();
  const m = useApiMutation<{ ok: true }>("DELETE", path, {
    invalidate,
    onSuccess: () => {
      toast({ tone: "success", title: `Deleted ${what}` });
      onClose();
      onDeleted?.();
    },
  });
  return (
    <ConfirmDialog
      open={open}
      onClose={() => { onClose(); m.reset(); }}
      title={`Delete ${what}?`}
      description={description ?? "It is removed from lists and pickers. The record is kept in history and the audit log."}
      tone="danger"
      confirmLabel="Delete"
      optionalReason
      loading={m.isPending}
      error={m.error?.body.message}
      onConfirm={(reason) => m.mutate({ body: reason ? { reason } : {} })}
    >
      {children}
    </ConfirmDialog>
  );
}

export function DeleteAction({
  label = "Delete", size = "sm", variant = "ghost", iconOnly, ...rest
}: DeleteProps & {
  label?: string;
  size?: "sm" | "md";
  variant?: "ghost" | "outline" | "danger";
  iconOnly?: boolean;
}) {
  const [open, setOpen] = useState(false);
  return (
    <>
      <Button
        size={size}
        variant={variant}
        aria-label={iconOnly ? `${label} ${rest.what}` : undefined}
        title={iconOnly ? `${label} ${rest.what}` : undefined}
        icon={<Trash2 className="h-3.5 w-3.5" />}
        className={variant === "ghost" || variant === "outline" ? "text-red-600 hover:text-red-700 dark:text-red-400" : undefined}
        onClick={() => setOpen(true)}
      >
        {iconOnly ? null : label}
      </Button>
      <DeleteDialog {...rest} open={open} onClose={() => setOpen(false)} />
    </>
  );
}
