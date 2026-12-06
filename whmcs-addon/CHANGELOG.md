# WHMCS addon changelog

## 1.2.5

- Emit `host.disk_total_bytes` and `host.disk_scope` (`shared_volume` / `dedicated` / `unknown`) so ops can avoid false-critical disk alerts on multi-tenant shared volumes.
- Classify large volumes (> 2 TiB) and common shared-hosting path shapes as `shared_volume` without sending filesystem paths.

## 1.2.4

- Trust empty GetModuleQueue API success (emit zero `module_queue` block; no table fallback).
- Fix `tblmodulequeue` column `last_attempt_error` (was incorrect `last_error`).
- Record/log sanitized module-queue collection failures; emit `module_queue_unavailable` when both API and table fail.

## 1.2.3

- Emit five-key integer `module_queue.by_action` for schema 1.1 ingestion.
