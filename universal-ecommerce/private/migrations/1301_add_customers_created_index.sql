-- Task 13. "New customers in this period" counts customers by created_at.
CREATE INDEX idx_customers_created ON customers (created_at);
