-- Allow adoption listings to be marked as returned to the clinic.
ALTER TABLE adoption_records DROP CONSTRAINT IF EXISTS adoption_records_status_check;
ALTER TABLE adoption_records ADD CONSTRAINT adoption_records_status_check
  CHECK (status IN ('Available','Pending','Adopted','Returned'));
