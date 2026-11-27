# FreshCart Orders API

A Laravel backend API for **FreshCart**, a local grocery delivery business. It handles fast order placement with concurrency-safe stock management, background invoice generation, queued confirmation emails, order cancellation, rate limiting, and scheduled cleanup of stale pending orders.

## Tech Stack

- **PHP** 8.2+ (tested on PHP 8.3+)
- **Laravel** (with `routes/api.php` under `/api/v1`)
- **MySQL 8**
- **Database Queue Driver** (`QUEUE_CONNECTION=database`)
- **Log Mail Driver** (`MAIL_MAILER=log`)
- **Pest** for automated feature tests

---

## Setup Steps

1. **Clone the repository and enter the project directory:**
   ```bash
   cd FreshCart
   ```

2. **Install PHP dependencies:**
   ```bash
   composer install
   ```

3. **Create your environment file and generate an app key:**
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

4. **Configure MySQL in `.env`:**
   Create a MySQL database named `FreshCart` (or update `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` in `.env` to match your local MySQL setup):
   ```env
   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=FreshCart
   DB_USERNAME=root
   DB_PASSWORD=

   QUEUE_CONNECTION=database
   MAIL_MAILER=log
   ```

5. **Run migrations and seeders:**
   ```bash
   php artisan migrate --seed
   ```
   To wipe and rebuild the database from scratch with the 12 seeded grocery products:
   ```bash
   php artisan migrate:fresh --seed
   ```

6. **Start the API server:**
   ```bash
   php artisan serve
   ```
   The API will be available at `http://127.0.0.1:8000/api/v1`.

---

## Running the Queue Worker

Orders are saved as `pending` during checkout and processed in the background by the `ProcessOrder` job (which generates the HTML invoice in `storage/app/invoices/{order_number}.html` and queues the `OrderConfirmation` email).

Start the queue worker in a separate terminal:
```bash
php artisan queue:work
```

To process a single job and exit (useful for local verification):
```bash
php artisan queue:work --once
```

Confirmation emails are written to `storage/logs/laravel.log` because `MAIL_MAILER=log` is used.

---

## Running the Scheduler (Bonus: Stale Order Cleanup)

Pending orders older than 30 minutes can be automatically cancelled (returning their reserved stock) via the `orders:cancel-stale` command, scheduled every 5 minutes in `routes/console.php`.

Run it once manually:
```bash
php artisan orders:cancel-stale
```

Or run Laravel's local scheduler loop:
```bash
php artisan schedule:work
```

---

## Admin Bulk Cancellation (`orders:cancel-all`)

> **Warning (Admin Tool Only):** Unlike the public API endpoint `POST /api/v1/orders/{order_number}/cancel` (which only allows cancelling `pending` orders), `orders:cancel-all` is a CLI admin command that safely cancels **all** non-cancelled orders (`pending`, `processing`, `completed`, and `failed`), locks rows in MySQL inside per-order transactions, and returns their stock without deleting invoice files or sending emails. Already-cancelled orders are skipped so stock is never returned twice.

Preview what would happen without making any database changes:
```bash
php artisan orders:cancel-all --dry-run
```

Run interactively (prompts for confirmation before changing anything):
```bash
php artisan orders:cancel-all
```

Run non-interactively (skips the confirmation prompt):
```bash
php artisan orders:cancel-all --force
```

---

## Running Tests

Run the full automated test suite (uses an in-memory SQLite database configured in `phpunit.xml`):
```bash
php artisan test
```

---

## API Endpoints

All endpoints return JSON using Laravel API Resources and a consistent error format (`{"message": "...", "errors": {...}}`).

| Method | Endpoint | Description |
| :--- | :--- | :--- |
| `GET` | `/api/v1/products` | List products (paginated, 15 per page) |
| `POST` | `/api/v1/orders` | Place a new order (rate-limited to 10 requests/min per IP) |
| `GET` | `/api/v1/orders` | List orders (paginated, filterable by `?status=` and `?customer_email=`) |
| `GET` | `/api/v1/orders/{order_number}` | Show a single order with its items and product names |
| `POST` | `/api/v1/orders/{order_number}/cancel` | Cancel a `pending` order and return stock |

See [`docs/API_EXAMPLES.md`](docs/API_EXAMPLES.md) for copy-paste cURL commands and sample responses, and [`docs/CODE_EXPLANATION.md`](docs/CODE_EXPLANATION.md) for a plain-English walkthrough of every file.

---

## Assumptions

- **`order_number` generation:** Uses the format `FC-YYYYMMDD-NNNN` where `NNNN` is the zero-padded auto-increment `orders.id` (e.g., `FC-20261125-0001`). Because MySQL's `AUTO_INCREMENT` guarantees unique IDs even under concurrent requests, this avoids race conditions without needing a separate sequence table. (Note: if order IDs exceed 9999, `sprintf('%04d', $id)` naturally expands to 5+ digits without colliding.)
- **Duplicate `product_id` entries in one order:** If a client sends the same `product_id` multiple times in `items`, `PlaceOrderAction` merges them by summing their quantities before checking stock and creating a single `order_items` row per product.
- **Server-side pricing:** Client-supplied prices or totals are ignored; `unit_price`, `subtotal`, and `total` are always calculated on the server from the `products` table using integer cents to avoid floating-point rounding errors.
- **Invoice storage:** HTML invoices are written to `storage/app/invoices/{order_number}.html` via a dedicated `invoices` filesystem disk in `config/filesystems.php`, and `orders.invoice_path` stores `invoices/{order_number}.html`.
- **No authentication required:** Per the core requirements, endpoints are open (authentication was an optional bonus).
- **Rate limiting:** `POST /api/v1/orders` is limited to 10 requests per minute per IP address.

---

## AI Disclosure

This project was built with the assistance of **Laravel Boost** and **Antigravity**:

- **Laravel Boost:** Used for Laravel development tooling and project context integration.
- **Antigravity:** Used to assist with implementing the API controllers, actions (`PlaceOrderAction`, `CancelOrderAction`), queued job (`ProcessOrder`), queued mailable (`OrderConfirmation`), consistent JSON exception handling, rate limiting, stale order cleanup command, Pest feature tests, and documentation (`README.md`, `docs/API_EXAMPLES.md`, and `docs/CODE_EXPLANATION.md`).

All code was reviewed, tested with `php artisan test`, and verified end-to-end against MySQL and a live queue worker.
