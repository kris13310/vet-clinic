# VETCARE account recovery

VETCARE does not provide automated password-reset emails. The Resend integration and reset-link endpoints have been removed to keep the project deployable without paid email services or a custom domain.

## If a user forgets their password

- The sign-in page directs the user to contact the clinic administrator.
- The administrator must handle the request through the clinic's approved account-management procedure.
- Never ask users to send passwords in chat, email, or support messages.
- Do not manually set a plaintext password in the database. Passwords must remain securely hashed.

## Authentication security

- Passwords are stored using PHP's server-side `password_hash()`.
- Login attempts are rate-limited in PostgreSQL.
- PHP sessions and existing role-based access remain unchanged.
- Existing password-reset database columns may remain in older databases for compatibility; they are no longer used by the application.
