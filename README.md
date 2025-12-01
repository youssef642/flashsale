## Overview

This API implements a flash sale checkout system that:
- Handles high concurrent traffic without overselling inventory
- Supports temporary holds (~2 minutes) that immediately reduce availability
- Processes orders from valid holds
- Handles idempotent payment webhooks that may arrive out-of-order

## Requirements

- PHP 8.2+
- Laravel 12
- MySQL (InnoDB)
- Any Laravel cache driver (database/file/memcached/redis/etc.)

## Installation

1. Clone the repository
2. Install dependencies:
   ```bash
   composer install
   ```
3. Copy environment file:
   ```bash
   cp .env.example .env
   ```
4. Generate application key:
   ```bash
   php artisan key:generate
   ```
5. Configure your database in `.env`
6. Run migrations:
   ```bash
   php artisan migrate
   ```
7. Seed the database with initial product:
   ```bash
   php artisan db:seed
   ```
8.run queue worker:
```bash
  php artisan schedule:work
```
9. Run application:
```bash
  php artisan serve
```

## API Endpoints

### 1. Get Product
**GET** `/api/products/{id}`

Returns product information with accurate available stock.

```

### 2. Create Hold
**POST** `/api/holds`

Creates a temporary reservation for a product (expires in 2 minutes).

### 3. Create Order
**POST** `/api/orders`

Creates an order from a valid, unexpired hold.

### 4. Payment Webhook
**POST** `/api/payments/webhook`

Processes payment webhook with idempotency support. Can handle duplicate requests and out-of-order delivery.

## Architecture

### Concurrency Handling

The system uses database row-level locking (`lockForUpdate()`) to prevent race conditions:

1. **Creating Holds**: Product row is locked when checking and reserving stock
2. **Creating Orders**: Hold row is locked when validating and using the hold
3. **Processing Webhooks**: Both webhook and order rows are locked for idempotent processing

### Available Stock Calculation

Available stock is calculated in real-time as:
```
available_stock = total_stock - active_holds - paid_orders
```

- **Active holds**: Holds that are not used and not expired
- **Paid orders**: Orders with status "paid" (stock is permanently reserved)

### Holds System

- Holds expire after 2 minutes
- Expired holds are automatically released by a scheduled job running every minute
- Holds immediately reduce availability for other requests
- Each hold can only be used once to create an order

### Payment Webhook Processing

- **Idempotent**: Same `idempotency_key` returns the same result without side effects
- **Out-of-order safe**: If order doesn't exist yet, returns 202 Accepted (payment provider should retry)
- **Unique constraint**: Database enforces uniqueness of `idempotency_key`

## Scheduled Jobs

The system includes a scheduled job that runs every minute to expire unused holds:

```bash
php artisan schedule:work
```

## Database Schema

### Products
- `id`, `name`, `price`, `stock`, `created_at`, `updated_at`

### Holds
- `id`, `product_id`, `quantity`, `expires_at`, `used`, `created_at`, `updated_at`
- Indexes on `expires_at` and composite `(product_id, used, expires_at)`

### Orders
- `id`, `hold_id` (unique), `status` (pending/paid/cancelled), `total_amount`, `created_at`, `updated_at`

### Payment Webhooks
- `id`, `idempotency_key` (unique), `order_id`, `status`, `payload`, `processed_at`, `created_at`, `updated_at`

## Testing

### Running Tests

The project uses Pest PHP for testing. Run all tests with:

```bash
php artisan test
```

Or run specific test files:

```bash
php artisan test --filter=PaymentWebhookTest
php artisan test tests/Feature/PaymentWebhookTest.php
```

### Test Coverage

The test suite includes:

1. **Payment Webhook Tests** (`tests/Feature/PaymentWebhookTest.php`)
   - Idempotent webhook processing (duplicate requests)
   - Success and failure webhook scenarios
   - Hold release on payment failure
   - Out-of-order webhook delivery handling

2. **Concurrency Tests**
   - Multiple simultaneous hold requests
   - Stock overselling prevention
   - Hold expiration and release

### Manual Testing with Postman

A Postman collection is included: `Flash_Sale_API.postman_collection.json`
## Performance Optimizations

The system includes several performance optimizations:

1. **Query Optimization**
   - Uses database-level `SUM()` instead of loading records into memory
   - Eager loading to prevent N+1 queries
   - Optimized joins for stock calculations

2. **Caching Strategy**
   - Product responses cached for 3 seconds
   - Cache invalidation on stock changes
   - Reduces database load during burst traffic

3. **Batch Operations**
   - Expired holds updated in batch
   - Reduces database round trips

4. **Database Indexes**
   - Indexed columns for fast lookups
   - Composite indexes for common query patterns

**Issue: "Insufficient stock available" even when stock exists**
- Check if holds have expired (run `php artisan schedule:run`)
- Verify expired holds job is running
- Check database for expired holds with `used = false`

**Issue: "Hold has expired" immediately after creation**
- Verify server time is correct
- Check `expires_at` value in database
- Ensure timezone is configured correctly

**Issue: Webhook returns "Order not found"**
- Verify order was created successfully
- Check if order_id matches
- Ensure webhook is sent after order creation

**Issue: Slow response times**
- Check database indexes are created
- Verify cache driver is working
- Monitor database query performance
- Consider using Redis for caching


## Notes

- The system is designed for high concurrency scenarios
- Stock availability is cached for 3 seconds to handle burst traffic
- Cache is invalidated when stock-affecting operations occur
- All critical operations use database transactions
- The system prevents overselling through row-level locking
- Webhooks are idempotent and safe for retries
- Expired holds are automatically released every minute
