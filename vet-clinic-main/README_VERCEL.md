# Deploy the Veterinary Clinic System on Vercel + Supabase

This folder is the **Vercel version** of the project. The XAMPP version is separate and unchanged.
Database: Supabase (PostgreSQL). Pictures: Supabase Storage. Hosting: Vercel (PHP in a FrankenPHP Docker container).

```
Dockerfile, Caddyfile        how Vercel builds and serves the PHP app
public/                      the website (HTML/JS/CSS) and the PHP API
supabase/schema.sql          run this once in Supabase
.env.example                 the settings to enter in Vercel
```

## 1. Supabase (database + picture storage)
1. Create a project at supabase.com. Choose the region closest to your users and save the **database password**.
2. Open **SQL Editor > New query**, paste all of `supabase/schema.sql`, click **Run**.
   It creates the tables, enables RLS, revokes public Data API access, sets default-deny privileges for future tables/sequences, and creates the public `pet-photos` bucket.
3. If you are upgrading an existing database rather than creating a fresh one, apply the SQL files in `supabase/migrations/` in filename order. The current workflow migrations cover photo cleanup retries, medical report revision history, Returned adoption status, medical-report pet deletion protection, and workflow query indexes. The default-privileges migration is also included for existing projects.
4. Click **Connect** (top bar) and copy the **Transaction pooler** details:
   host, port (6543), database (`postgres`), user (`postgres.<project-ref>`).
5. Open **Project Settings > API Keys** and copy the **Project URL** and the **secret key** (the `service_role` key on the "Legacy" tab also works; either is fine).
   This key is a master secret: only paste it into Vercel, never into code, GitHub or the browser.

## 2. GitHub
Create or use the GitHub repository and keep the `vet-clinic-main/` folder intact. Its `Dockerfile` and `Caddyfile` are at the top level of that folder; Vercel must use that folder as its Root Directory.
Do not commit a real `.env` file (`.gitignore` already blocks it).

## 3. Vercel
1. vercel.com > **Add New > Project** > import the repository.
2. In the project setup, set **Root Directory** to `vet-clinic-main` (the `Dockerfile`, `Caddyfile`, `public/`, and `supabase/` folder are inside it). Do not leave the Root Directory at the repository root.
3. Vercel detects the `Dockerfile` in that root directory and uses the **Container** preset.
4. Add these **Environment Variables** (see `.env.example`), then **Deploy**:

| Name | Value |
|---|---|
| `DB_HOST` | pooler host from step 1.4 |
| `DB_PORT` | `6543` |
| `DB_NAME` | `postgres` (Supabase database name) |
| `DB_USER` | `postgres.<project-ref>` |
| `DB_PASSWORD` | your database password |
| `SUPABASE_URL` | Project URL (`https://<ref>.supabase.co`) |
| `SUPABASE_SERVICE_KEY` | the service_role key |
| `SUPABASE_BUCKET` | `pet-photos` |
| `APP_URL` | Canonical public HTTPS domain (required for password recovery; pet owners must be able to open it without Vercel login) |
| `RESEND_API_KEY` | Resend API key (required for password recovery emails) |
| `MAIL_FROM` | Sender address verified in Resend, e.g. `VETCARE <no-reply@your-domain.com>` |

Add `DB_PASSWORD` and `SUPABASE_SERVICE_KEY` to both Preview and Production. This testing project currently uses the same Supabase project and its `postgres` database for both environments. The Vercel environment-variable audit confirmed that `DB_NAME=postgres` is configured for Preview and Production. If Preview must be isolated, create a separate Supabase project and set Preview-specific `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `SUPABASE_URL`, and `SUPABASE_SERVICE_KEY` values. Do not point Preview at a database containing production records when running destructive tests. Vercel currently reports Authentication/SSO protection for non-custom domains on this testing project; its `*.vercel.app` URLs should not be used as the public Pet Owner URL while that protection is enabled. Attach a public custom domain or change the protection scope to preview-only before public launch, while keeping Preview protected. Set `APP_URL` to that public domain. `APP_URL`, `RESEND_API_KEY`, and `MAIL_FROM` are currently absent from Vercel, so password-recovery email remains disabled until they are configured. Add the email variables to both Preview and Production if you want password recovery in both environments. Never expose these values in frontend code or commit them to Git.

## 4. Check it works
Open `https://YOUR-SITE.vercel.app/api/health.php`. You should see `"ok":true` with every item `true`.
If something is `false`:

| Item | Meaning |
|---|---|
| (error "Cannot connect") | wrong `DB_*` values, or use the pooler host, not `db.<ref>.supabase.co` |
| `tables`, `columns`, or `features`: false | `schema.sql` or one of the required migrations was not applied, was applied to another project, or the schema is outdated |
| `sessions_table`: false | same: re-run `schema.sql` |
| `storage_configured`: false | `SUPABASE_URL` / `SUPABASE_SERVICE_KEY` missing in Vercel |
| `storage_bucket`: false | bucket `pet-photos` missing, or wrong service key |

After changing environment variables, **redeploy**.

## 5. First accounts
1. Open the site and **sign up**. Sign-up always creates a Pet Owner account.
2. Make yourself the administrator: Supabase > **SQL Editor**:
   ```sql
   UPDATE users SET role = 'Administrator', status = 'Active' WHERE username = 'YOUR_USERNAME';
   ```
3. Sign in, open **Users**, add the clinic's doctor with the role **Veterinarian** (or run
   `UPDATE users SET role = 'Veterinarian' WHERE username = '...';`). That person is assigned to appointments automatically. Public Pet Owner registrations remain Inactive until approved by an administrator.
4. Set the clinic hours/closed days in `public/api/helpers.php` if needed, then redeploy.

## Notes
- Local test (optional): install Docker + the Vercel CLI, then `vercel dev --local`.
- Sessions are stored in the `php_sessions` table, so logins survive container restarts.
- Pet pictures are stored in Supabase Storage; the picture's public URL is saved in `pets.photo_path`.
- Supabase's free projects pause after a period of inactivity; the first visit afterwards can be slow or fail until it wakes.
- Back up regularly (Supabase > Database > Backups, or export from the SQL Editor).

## If sign-up says "Invalid server response" or "Server error"
1. Open `https://YOUR-SITE/api/auth.php?action=me`. A working server answers `{"success":false,"message":"You are not signed in."}`.
2. Open `/api/health.php` and fix whichever item is `false`.
3. In Vercel add the environment variable `APP_DEBUG` = `1`, redeploy, and try again: the message now includes the technical reason.
   Remove `APP_DEBUG` again when everything works.
4. Vercel > your project > **Logs** shows the server's own error lines.
