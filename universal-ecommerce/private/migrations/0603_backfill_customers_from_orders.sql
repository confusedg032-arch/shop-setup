-- Developer step. One customer per distinct order phone (name and email from that phone's newest order),
-- then link existing orders. Safe on an empty orders table and on a database that already has orders.
-- The migration runner applies each file once; the NOT EXISTS / IS NULL guards also make a manual re-run harmless.
INSERT INTO customers (name, phone, email, is_registered, first_order_at, last_order_at, created_at, updated_at)
SELECT o.customer_name, o.phone, o.email, 0, agg.first_at, agg.last_at, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
FROM orders o
JOIN (SELECT phone, MIN(created_at) AS first_at, MAX(created_at) AS last_at, MAX(id) AS last_id FROM orders GROUP BY phone) agg ON agg.last_id = o.id
WHERE NOT EXISTS (SELECT 1 FROM customers c WHERE c.phone = o.phone);
-- customer_id values that point at nothing would block the foreign key in the next file
UPDATE orders SET customer_id = NULL WHERE customer_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM customers c WHERE c.id = orders.customer_id);
UPDATE orders SET customer_id = (SELECT c.id FROM customers c WHERE c.phone = orders.phone) WHERE customer_id IS NULL AND EXISTS (SELECT 1 FROM customers c WHERE c.phone = orders.phone);
