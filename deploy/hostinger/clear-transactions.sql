-- Clear every transaction from ONE company's database, keeping its masters.
--
-- Emptied: Purchase Book (purchase requests, quotation requests, purchase orders, GRNs, purchase entries,
--          purchase returns and replacements), Sales Book (quotations, sales orders, delivery notes,
--          tax, proforma, POS and Souq invoices, sales entries, sales returns and replacements), Supply Management (stock
--          adjustments, transfers, reservations, damage restocks). Document numbers start again from 1,
--          and stock goes back to each item's opening stock.
-- Kept:    items, brands, categories, UOMs, stock points and racks, suppliers, customers (with their
--          contacts, documents, quotation items, orders and PO tabs), employees, users and their access,
--          company profile and terms.
--
-- This cannot be undone. Export the database first (phpMyAdmin → Export → Quick → SQL).
-- How to run: phpMyAdmin → click the company's database on the left → Import → choose this file → Import.
-- Repeat for each company's database. Users should refresh the page afterwards.

SET FOREIGN_KEY_CHECKS = 0;

-- Purchase Book
TRUNCATE TABLE purchase_request_items;
TRUNCATE TABLE purchase_requests;
TRUNCATE TABLE quotation_request_items;
TRUNCATE TABLE quotation_request_suppliers;
TRUNCATE TABLE quotation_requests;
TRUNCATE TABLE purchase_order_items;
TRUNCATE TABLE purchase_orders;
TRUNCATE TABLE grn_items;
TRUNCATE TABLE grns;
TRUNCATE TABLE purchase_entry_items;
TRUNCATE TABLE purchase_entries;
TRUNCATE TABLE purchase_return_items;
TRUNCATE TABLE purchase_returns;
TRUNCATE TABLE purchase_replacement_items;
TRUNCATE TABLE purchase_replacements;

-- Sales Book
TRUNCATE TABLE quotation_items;
TRUNCATE TABLE quotations;
TRUNCATE TABLE sales_order_items;
TRUNCATE TABLE sales_orders;
TRUNCATE TABLE delivery_note_items;
TRUNCATE TABLE delivery_notes;
TRUNCATE TABLE tax_invoice_items;
TRUNCATE TABLE tax_invoices;
TRUNCATE TABLE proforma_invoice_items;
TRUNCATE TABLE proforma_invoices;
TRUNCATE TABLE pos_invoice_items;
TRUNCATE TABLE pos_invoices;
TRUNCATE TABLE souq_invoice_items;
TRUNCATE TABLE souq_invoices;
TRUNCATE TABLE sales_entry_items;
TRUNCATE TABLE sales_entries;
TRUNCATE TABLE sales_return_items;
TRUNCATE TABLE sales_returns;
TRUNCATE TABLE sales_replacement_items;
TRUNCATE TABLE sales_replacements;

-- Supply Management
TRUNCATE TABLE stock_adjustment_items;
TRUNCATE TABLE stock_adjustments;
TRUNCATE TABLE stock_transfer_items;
TRUNCATE TABLE stock_transfers;
TRUNCATE TABLE stock_reservation_items;
TRUNCATE TABLE stock_reservations;
TRUNCATE TABLE damage_restocks;

SET FOREIGN_KEY_CHECKS = 1;

-- Tell open dashboards that data changed, so they reload it.
UPDATE data_versions SET version = version + 1;
