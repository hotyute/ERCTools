ALTER TABLE hub_leave_requests
    ADD COLUMN IF NOT EXISTS next_year_days DECIMAL(6,2) NOT NULL DEFAULT 0.00 AFTER requested_days;

ALTER TABLE hub_leave_entitlements
    ADD COLUMN IF NOT EXISTS advance_used_days DECIMAL(6,2) NOT NULL DEFAULT 0.00 AFTER used_days;
