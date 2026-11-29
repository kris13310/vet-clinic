-- Support the most common staff appointment and adoption listing queries.
CREATE INDEX IF NOT EXISTS idx_appointments_vet_schedule
  ON public.appointments (veterinarian_id, appointment_date DESC, appointment_time DESC);

CREATE INDEX IF NOT EXISTS idx_adoption_records_status_created
  ON public.adoption_records (status, created_at DESC);
