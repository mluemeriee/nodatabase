# Aiven No Longer Required

This project now stores application data in JSON files through `json_pdo.php`.
You do not need Aiven, MySQL, MariaDB, `DATABASE_URL`, or TLS CA settings for
the application data layer.

By default, JSON table files live in `data/`. To store them somewhere else,
set:

```bash
JSON_DB_DIR=/path/to/persistent/data
```

On first boot, if the JSON files do not exist, the app seeds them from
`helios_db.sql`.
