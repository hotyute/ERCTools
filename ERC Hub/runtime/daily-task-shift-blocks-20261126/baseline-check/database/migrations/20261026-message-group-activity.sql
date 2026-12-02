-- Additive only: existing messages and group memberships stay unchanged.
ALTER TABLE hub_message_conversations
    ADD COLUMN IF NOT EXISTS closed_at DATETIME NULL AFTER group_name;
ALTER TABLE hub_private_messages
    ADD COLUMN IF NOT EXISTS system_event VARCHAR(40) NULL AFTER is_forwarded;
