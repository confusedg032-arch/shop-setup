-- Task F5. What the shop pays for one unit, so profit reports (I) read a stored number instead of guessing.
-- NULL means the owner has not entered a cost yet: it is not zero, and a report can say so instead of showing
-- a profit that was never earned. order_items keeps the cost of the moment of sale, so changing a product's
-- cost later does not rewrite the profit of orders already placed.
ALTER TABLE products
  ADD COLUMN cost_price DECIMAL(12,2) NULL DEFAULT NULL;

ALTER TABLE product_variants
  ADD COLUMN cost_price DECIMAL(12,2) NULL DEFAULT NULL;

ALTER TABLE order_items
  ADD COLUMN cost_price DECIMAL(12,2) NULL DEFAULT NULL;
