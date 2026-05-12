# Render Deployment

This project is a PHP app that stores application data in JSON files. Render does not provide a native PHP runtime, so this repo includes a Dockerfile for the PHP web service.

## 1. Prepare persistent storage

Attach a Render persistent disk if you want data to survive deploys and restarts. Mount it at `/var/www/html/data`, or set `JSON_DB_DIR` to the disk path you choose.

On first boot, the app creates one JSON file per table. If no JSON data exists yet, it seeds those files from `helios_db.sql`.

## 2. Deploy on Render

1. Push this repository to GitHub.
2. In Render, create a new Blueprint from the repository. Render will use `render.yaml` and the included Dockerfile.
3. Set `APP_URL` to the final Render URL, for example `https://helios-academic-hub.onrender.com`.

For a manual Render service, choose `Docker` as the runtime and keep the default Dockerfile path `./Dockerfile`.

## 3. Create the first admin

Run a one-off shell command in Render with these environment variables set:

- `ADMIN_EMAIL`
- `ADMIN_PHONE`
- `ADMIN_PASSWORD`
- Optional: `ADMIN_USERNAME`, `ADMIN_FIRSTNAME`, `ADMIN_LASTNAME`

Command:

```bash
php tools/create_admin.php
```

## 4. Required environment variables

Copy `.env.example` into Render's environment settings and fill in real values for:

- `JSON_DB_DIR`
- `HELIOS_SECRET_KEY`
- `SMTP_USERNAME`
- `SMTP_PASSWORD`
- `SMTP_FROM_EMAIL`
- `TWILIO_ACCOUNT_SID`
- `TWILIO_AUTH_TOKEN`
- `TWILIO_VERIFY_SERVICE_SID`

Keep `HELIOS_SECRET_KEY` unchanged after accounts exist, because it is used to encrypt stored email and phone values.

## 5. Uploads and JSON data

User uploads are written under `uploads/`, and JSON data is written under `data/` unless `JSON_DB_DIR` points elsewhere. Render web service filesystems are ephemeral unless you add a persistent disk. For production, attach persistent storage for both paths or move uploads to object storage.
