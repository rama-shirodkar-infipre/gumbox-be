# Gumbox API (in progress)

Laravel 12 and Sanctum provide a partial API: health, cities, service areas, categories, services, customer registration, customer and staff login, logout, profile read, customer-owned addresses, a city-scoped admin customer directory and a scoped admin catalogue. The migrations currently cover identity and catalogue only. The pilot seeder loads roles, cities, areas, categories, services and service prices, but no accounts.

## Database setup

Use a new, empty database. Configure `.env` for the target MySQL 8.4 instance, then run `php artisan migrate` and `php artisan db:seed`. The Laravel MySQL connection uses the PDO MySQL driver and creates InnoDB tables. The seeder expects empty role and catalogue tables and is intended to run once. Do not import the supplied full SQL schema into the same database: it duplicates these tables.

The local WAMP installation is configured to use the `gumbox` MySQL database on `127.0.0.1:3306`. It currently runs MySQL 8.0.31; the design targets 8.4. The earlier SQLite files remain untouched as local backups. Use a separate empty database for a new installation rather than running a destructive reset against an existing database.

## Local or staging staff login

After seeding a new database, run `php artisan gumbox:staging-staff` and follow its prompts. The password is entered interactively and no default credentials are created. Choose the `OPERATIONS` role and a city to use the currently implemented customer directory and master-data pages. The command is disabled outside the local and staging environments. Start the backend using `php artisan serve`; the PHP admin defaults to `http://127.0.0.1:8000/api/v1`. Set `GUMBOX_API_URL` in the PHP admin environment when using a different API URL.

The browser calls `POST /api/v1/login` directly. CORS permits `http://localhost` and `http://127.0.0.1` by default; set `ADMIN_ALLOWED_ORIGINS` in the Laravel environment to a comma-separated list of exact frontend origins, including ports, for other environments. Use HTTPS outside local development.

## Remaining work

Vendor onboarding, bookings and scheduling, subscriptions, payments, refunds, settlements, admin write operations, password reset and the rest of the schema are not implemented. MySQL 8.4 migration and integration checks have not been run. There are no seeded login credentials. This API is not ready for staging or production.
