ALTER TABLE hub_schematic_annotations
    ADD COLUMN IF NOT EXISTS secondary_area VARCHAR(120) NOT NULL DEFAULT '' AFTER area;
