-- Speed up bounded retry scans for photo cleanup jobs waiting past their backoff.
CREATE INDEX IF NOT EXISTS photo_cleanup_queue_retry_idx
  ON public.photo_cleanup_queue (updated_at, created_at);
