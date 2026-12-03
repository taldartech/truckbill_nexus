# Disposable MySQL 8.4 test database (local)

**Container (typical):** `truckbill-mysql84-test`  
**Host port:** `3307` → container `3306`  
**Credentials (match CI / historical local certs):**

| Variable        | Value                                                         |
| --------------- | ------------------------------------------------------------- |
| `DB_CONNECTION` | `mysql`                                                       |
| `DB_HOST`       | `127.0.0.1`                                                   |
| `DB_PORT`       | `3307`                                                        |
| `DB_DATABASE`   | `nexus_test` (or `truckbill_mysql_test` / `nexus_mysql_test`) |
| `DB_USERNAME`   | `nexus_user`                                                  |
| `DB_PASSWORD`   | `secret`                                                      |

## One-time privileges

```bash
docker exec truckbill-mysql84-test mysql -uroot -psecret -e \
  "CREATE DATABASE IF NOT EXISTS nexus_test; \
   GRANT ALL PRIVILEGES ON nexus_test.* TO 'nexus_user'@'%'; \
   FLUSH PRIVILEGES;"
```

## Focused Pest

```bash
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3307 \
DB_DATABASE=nexus_test DB_USERNAME=nexus_user DB_PASSWORD=secret \
php artisan test --compact tests/Feature/OwnerSubscriptionOverviewCompletenessTest.php
```

Do **not** use a guessed password such as `nexus_secret` — that produces `Access denied for user 'nexus_user'@'172.17.0.1'`.
