-- orders.customer_id already has the index idx_orders_customer (task 05), so only the foreign key is added.
ALTER TABLE orders ADD CONSTRAINT fk_orders_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE SET NULL;
