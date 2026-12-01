# Backup and Restore (SQLite Example)

## Backup

```powershell
pwsh -File .\infra\backup\backup_sqlite.ps1
```

## Restore

```powershell
pwsh -File .\infra\backup\restore_sqlite.ps1 -BackupFile .\infra\backup\database.20260101-120000.sqlite
```

## Restore drill con evidencia

```powershell
pwsh -File .\infra\backup\run_restore_drill.ps1 -Environment staging
```

El script genera evidencia en `botica-san-juan-backend/logs/backup-evidence/<timestamp>/summary.json`.

## Recommended policy

1. Run backup daily.
2. Keep at least 7 daily backups and 4 weekly backups.
3. Validate restore at least once per month in staging.
4. Store checksum evidence (SHA256) per backup.

## Respaldo diario automático de producción (Neon)

`.github/workflows/backup-diario.yml` respalda la base de producción en Neon
todos los días a las **03:00 hora de Perú** (`cron: '0 8 * * *'`) y a demanda
(`workflow_dispatch`, pestaña *Actions* → *Respaldo diario PostgreSQL (Neon)* →
*Run workflow*).

| Paso | Qué hace |
|---|---|
| `pg_dump` 16 | Volcado del esquema `public`, formato custom, compresión 9 |
| Validación | `pg_restore --list` debe listar las tablas con datos |
| Cifrado | GPG simétrico AES-256 antes de salir del runner (el repositorio es público) |
| Guardado | Artefacto del workflow, **retención 14 días** |
| Aviso | GitHub envía correo al propietario si la corrida falla |

Secretos del repositorio (*Settings → Secrets and variables → Actions*), que
nunca se imprimen ni se versionan:

- `NEON_DATABASE_URL`: cadena de conexión de Neon (rama `production`, base
  `botica_san_juan`, con `sslmode=require`). Basta un rol con lectura.
- `BACKUP_PASSPHRASE`: frase de cifrado. Guárdala también fuera de GitHub
  (gestor de contraseñas): sin ella el respaldo no se puede abrir.

### Restaurar un respaldo diario

```powershell
gh run download <id-de-la-corrida> --repo ChrisRafaile/botica-san-juan --dir .\restaurar
gpg --decrypt .\restaurar\respaldo-neon-*\botica-*.dump.gpg > botica.dump
pg_restore --no-owner --no-privileges --clean --if-exists -d <base-destino> botica.dump
```

Restaurar primero sobre una base o rama de prueba (ver
`run_restore_drill_postgres.ps1` y el simulacro de Neon en
`docs/evidencias/continuidad/CON-04-simulacro-neon.md`), nunca directamente
sobre producción.
