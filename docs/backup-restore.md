# Backup & Restore Guide

## Database Backup (PostgreSQL)

### Automated Daily Backup
Add to crontab (`crontab -e`):
```bash
0 2 * * * pg_dump -U aviation_user -h localhost aviation_evidence | gzip > /backups/aviation_evidence_$(date +\%Y\%m\%d).sql.gz
```

### Manual Backup
```bash
pg_dump -U aviation_user -h localhost -Fc aviation_evidence > backup.dump
```

### Restore from Backup
```bash
# Stop the application first
sudo systemctl stop nginx
sudo systemctl stop php8.2-fpm

# Drop and recreate database
dropdb -U aviation_user aviation_evidence
createdb -U aviation_user aviation_evidence

# Restore
pg_restore -U aviation_user -d aviation_evidence -Fc backup.dump

# Restart services
sudo systemctl start php8.2-fpm
sudo systemctl start nginx
```

## File Storage Backup

### What to Backup
- `storage/app/reports/` — Generated evidence PDFs
- `storage/app/public/` — Any uploaded files
- `.env` — Environment configuration

### Automated Backup Script
```bash
#!/bin/bash
DATE=$(date +%Y%m%d)
tar -czf /backups/storage_$DATE.tar.gz /path/to/aviation-evidence/storage/app
tar -czf /backups/env_$DATE.tar.gz /path/to/aviation-evidence/.env
```

## Full System Backup
```bash
# Database + files in one command
pg_dump -U aviation_user aviation_evidence | gzip > db_backup.sql.gz
tar -czf full_backup.tar.gz db_backup.sql.gz storage/ .env
```

## Restore Checklist
1. ✅ Database restored from pg_dump
2. ✅ Storage files (reports) restored
3. ✅ `.env` file restored
4. ✅ Run `php artisan migrate --force` to catch any pending migrations
5. ✅ Run `php artisan config:cache && php artisan route:cache`
6. ✅ Restart queue worker: `sudo systemctl restart aviation-queue`

## Disaster Recovery
- **RTO (Recovery Time Objective):** < 1 hour
- **RPO (Recovery Point Objective):** 24 hours (daily backups)
- **Test restore:** Monthly on staging environment
