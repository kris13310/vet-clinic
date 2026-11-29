-- Preserve clinical records: a pet with a medical report cannot be deleted.
-- Keep live database behavior aligned with supabase/schema.sql.
ALTER TABLE public.medical_reports
  DROP CONSTRAINT IF EXISTS medical_reports_pet_id_fkey;

ALTER TABLE public.medical_reports
  ADD CONSTRAINT medical_reports_pet_id_fkey
  FOREIGN KEY (pet_id) REFERENCES public.pets(id) ON DELETE RESTRICT;
