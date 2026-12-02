-- Task 13. One covering index so the dashboard's order numbers (counts, sums, status counts, the sales chart) are read from the
-- index alone, bounded by created_at. Columns: created_at first (every dashboard query is a date range), then the columns it reads.
CREATE INDEX idx_orders_dashboard ON orders (created_at, order_status, payment_status, total);
