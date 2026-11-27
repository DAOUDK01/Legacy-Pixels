<?php

namespace App\Models\Concerns;

use LogicException;

/**
 * History and evidence rows are inserted once and never changed or removed through the application
 * (audit events, task events, attendance events, leave ledger, payroll approvals — sections 6, 8, 9, 16).
 * Corrections are new rows that reference the original.
 */
trait AppendOnly
{
    public static function bootAppendOnly(): void
    {
        static::updating(static function ($model): void {
            throw new LogicException(class_basename($model).' is append-only and cannot be updated.');
        });
        static::deleting(static function ($model): void {
            throw new LogicException(class_basename($model).' is append-only and cannot be deleted.');
        });
    }
}
