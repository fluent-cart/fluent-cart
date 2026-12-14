# Setup Test Environment

Verify (or bootstrap on a fresh machine) the wp-browser workspace at
`tests/codeception/`. Read `.claude/skills/testing/SKILL.md` first.

The workspace already exists in the repo (suites, support classes, factories,
specs). This command is for a fresh clone/machine — not for re-scaffolding.

## Step 1: Verify prerequisites

```bash
php -v          # 8.1+ required for the test workspace
composer --version
mysql -u root -p -e "SELECT 1"
```

## Step 2: Install and configure

```bash
cd tests/codeception && composer install
cp tests/codeception/.env.example tests/codeception/.env   # then edit DB credentials + WORDPRESS_ROOT_DIR
mysql -u root -p -e "CREATE DATABASE IF NOT EXISTS fct_test_DB"
vendor/bin/codecept build
```

`.env` keys: `WORDPRESS_ROOT_DIR` (absolute path to existing WP install —
WPLoader does not download WP), `FLUENT_CART` (plugin dir name),
`TEST_DB_*`, `TEST_TABLE_PREFIX`, `WORDPRESS_URL`, `WORDPRESS_DOMAIN`.

## Step 3: Smoke run

```bash
cd tests/codeception
vendor/bin/codecept run Unit
vendor/bin/codecept run Integration Integration/Database/TableExistenceTest.php
```

Suite names are case-sensitive. If Integration fails:
1. `.env` DB credentials wrong or test DB missing.
2. `register_argc_argv` must be On (`php -i | grep register_argc_argv`).
3. `tests/codeception/Integration/_bootstrap.php` must run `DBMigrator::migrate()` —
   activation hooks don't fire under WPLoader.

## Step 4: Report

Print PHP/MySQL/codeception versions, smoke test results, and the run commands
from the testing SKILL.md. Point to `/testing:write-cases` as the next step.
