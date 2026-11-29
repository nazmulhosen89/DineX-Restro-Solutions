<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class QRRS_Database {

    public static function create_tables() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );

        // Table Prefix
        $prefix = $wpdb->prefix . 'qrrs_';

        /**
         * 1. Restaurants Table (Updated with your fields)
         */
        $sql_restaurants = "CREATE TABLE {$prefix}restaurants (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            owner_id bigint(20) NOT NULL,
            restaurant_name varchar(255) NOT NULL,
            restaurant_logo varchar(255),
            phone varchar(20),
            bin_number varchar(100), -- Business Identification Number
            address text,
            currency_symbol varchar(10) DEFAULT '$',
            tax_percent decimal(5,2) DEFAULT 0.00,
            service_charge_percent decimal(5,2) DEFAULT 0.00,
            kitchen_mode varchar(30) DEFAULT 'active_kitchen',
            kitchen_capacity int(11) DEFAULT 1,
            pos_printer_settings text,
            report_printer_settings text,
            status varchar(20) DEFAULT 'active',
            services_json text,
            online_enabled tinyint(1) NOT NULL DEFAULT 0,
            online_token varchar(64) NOT NULL DEFAULT '',
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) $charset_collate;";

        /**
         * 2. Staff Table
         */
        $sql_staff = "CREATE TABLE {$prefix}staff (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            user_id bigint(20) NOT NULL,
            restaurant_id bigint(20) NOT NULL,
            staff_role varchar(50) NOT NULL,
            assigned_by bigint(20) NOT NULL,
            status varchar(20) DEFAULT 'active',
            full_name varchar(150) NOT NULL DEFAULT '',
            phone varchar(30) NOT NULL DEFAULT '',
            address text,
            salary_type varchar(12) NOT NULL DEFAULT 'monthly',
            salary_amount decimal(12,2) NOT NULL DEFAULT 0.00,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY user_id (user_id),
            KEY restaurant_id (restaurant_id)
        ) $charset_collate;";

        /**
         * 3. Tables (Dining Tables)
         */
        $sql_tables = "CREATE TABLE {$prefix}tables (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            table_name varchar(100) NOT NULL,
            capacity int(11) DEFAULT 0,
            qr_token varchar(100),
            status varchar(20) DEFAULT 'available',
            PRIMARY KEY (id),
            KEY restaurant_id (restaurant_id)
        ) $charset_collate;";

        /**
         * 4. Categories
         */
        $sql_categories = "CREATE TABLE {$prefix}categories (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            category_name varchar(255) NOT NULL,
            slug varchar(255) NOT NULL,
            image varchar(255) DEFAULT NULL,
            PRIMARY KEY (id),
            KEY restaurant_id (restaurant_id)
        ) $charset_collate;";

        /**
         * 5. Menu Items
         */
        $sql_items = "CREATE TABLE {$prefix}items (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            stock_item_id bigint(20) NOT NULL DEFAULT 0,
            stock_qty decimal(14,4) NOT NULL DEFAULT 0.0000,
            restaurant_id bigint(20) NOT NULL,
            category_id bigint(20) NOT NULL,
            item_name varchar(255) NOT NULL,
            item_image varchar(255),
            description text,
            portion_size varchar(100),
            variants_json text, 
            prep_time varchar(50),
            price decimal(10,2) NOT NULL,
            is_available tinyint(1) DEFAULT 1,
            is_tax_free tinyint(1) NOT NULL DEFAULT '0',
            PRIMARY KEY (id),
            KEY category_id (category_id)
        ) $charset_collate;";

        /**
         * 6. Orders
         */
        $sql_orders = "CREATE TABLE {$prefix}orders (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            table_name varchar(100) NOT NULL,   
            table_id bigint(20) NOT NULL,
            waiter_id bigint(20),
            order_type varchar(20) DEFAULT 'dine_in',
            order_source varchar(20) DEFAULT 'pos',
            verification_status varchar(30) DEFAULT 'approved',
            verified_by bigint(20) DEFAULT 0,
            verified_at datetime DEFAULT NULL,
            total_amount decimal(10,2) DEFAULT 0.00,
            tax_amount decimal(10,2) DEFAULT 0.00,
            service_charge decimal(10,2) DEFAULT 0.00,
            grand_total decimal(10,2) DEFAULT 0.00,
            delivery_charge decimal(10,2) NOT NULL DEFAULT 0.00,
            discount_amount decimal(10,2) DEFAULT 0.00,  
            final_total decimal(10,2) DEFAULT 0.00,       
            payment_method varchar(50) DEFAULT 'cash',    
            amount_received decimal(10,2) DEFAULT 0.00,  
            cash_returned decimal(10,2) DEFAULT 0.00,    
            order_status varchar(40) DEFAULT 'pending',
            tracking_code varchar(16) NOT NULL DEFAULT '',
            token_no varchar(10) NOT NULL DEFAULT '',
            token_date date DEFAULT NULL,
            rounding_amount decimal(10,2) NOT NULL DEFAULT 0.00,
            void_reason varchar(255) NOT NULL DEFAULT '',
            voided_at datetime DEFAULT NULL,
            voided_by bigint(20) NOT NULL DEFAULT 0,
            refund_reason varchar(255) NOT NULL DEFAULT '',
            refunded_at datetime DEFAULT NULL,
            refunded_by bigint(20) NOT NULL DEFAULT 0,
            refund_amount decimal(10,2) NOT NULL DEFAULT 0.00,
            cooking_started_at datetime DEFAULT NULL,
            ready_due_at datetime DEFAULT NULL,
            KEY tracking_code (tracking_code),
            ready_at datetime DEFAULT NULL,              
            payment_status varchar(20) DEFAULT 'unpaid',
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY restaurant_id (restaurant_id)
        ) $charset_collate;";

        /**
         * 7. Order Items
         */
        $sql_order_items = "CREATE TABLE {$prefix}order_items (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            order_id bigint(20) NOT NULL,
            item_id bigint(20) NOT NULL,
            restaurant_id int(11) NOT NULL,       
            item_name varchar(100) NOT NULL,      
            quantity int(11) NOT NULL,
            price decimal(10,2) NOT NULL,
            variants_selected text,
            size_value_ids varchar(255) NOT NULL DEFAULT '',
            size_name varchar(255) NOT NULL DEFAULT '',
            item_status varchar(20) DEFAULT 'pending',
            item_type varchar(20) DEFAULT 'original',
            inventory_deducted tinyint(1) DEFAULT 0,
            inventory_deducted_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            KEY order_id (order_id)
        ) $charset_collate;";

        /**
         * 8. Kitchen Sessions
         */
        $sql_kitchen_sessions = "CREATE TABLE {$prefix}kitchen_sessions (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            opened_by bigint(20),
            closed_by bigint(20) DEFAULT NULL,
            opened_at datetime NOT NULL,
            closed_at datetime DEFAULT NULL,
            status varchar(20) DEFAULT 'open',
            PRIMARY KEY (id),
            KEY restaurant_id (restaurant_id)
        ) $charset_collate;";

        /**
         * 9. Delivery customer details are kept separate so only approved
         * management screens ever query or expose personal delivery data.
         */
        $sql_order_customers = "CREATE TABLE {$prefix}order_customers (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            order_id bigint(20) NOT NULL,
            restaurant_id bigint(20) NOT NULL,
            customer_name varchar(255) NOT NULL,
            customer_phone varchar(50) NOT NULL,
            delivery_address text NOT NULL,
            delivery_note text,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY order_id (order_id),
            KEY restaurant_id (restaurant_id)
        ) $charset_collate;";

        /**
         * 9. Inventory Categories
         */
        $sql_inventory_categories = "CREATE TABLE {$prefix}inventory_categories (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            category_name varchar(255) NOT NULL,
            category_type varchar(50) DEFAULT 'raw_material',
            status varchar(20) DEFAULT 'active',
            created_by bigint(20) DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY restaurant_id (restaurant_id)
        ) $charset_collate;";

        /**
         * 10. Inventory Units
         */
        $sql_inventory_units = "CREATE TABLE {$prefix}inventory_units (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            unit_name varchar(100) NOT NULL,
            unit_code varchar(30) NOT NULL,
            unit_type varchar(50) DEFAULT 'count',
            base_unit_code varchar(30) DEFAULT '',
            conversion_factor decimal(14,4) DEFAULT 1.0000,
            status varchar(20) DEFAULT 'active',
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY unit_code (unit_code)
        ) $charset_collate;";

        /**
         * 11. Inventory Items
         */
        $sql_inventory_items = "CREATE TABLE {$prefix}inventory_items (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            category_id bigint(20) DEFAULT 0,
            unit_id bigint(20) NOT NULL,
            item_name varchar(255) NOT NULL,
            item_type varchar(50) DEFAULT 'raw_material',
            sku varchar(100) DEFAULT '',
            current_stock decimal(14,4) DEFAULT 0.0000,
            min_stock_level decimal(14,4) DEFAULT 0.0000,
            cost_per_unit decimal(14,4) DEFAULT 0.0000,
            storage_location varchar(255) DEFAULT '',
            status varchar(20) DEFAULT 'active',
            created_by bigint(20) DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            KEY restaurant_id (restaurant_id),
            KEY category_id (category_id),
            KEY unit_id (unit_id)
        ) $charset_collate;";

        /**
         * 12. Suppliers
         */
        $sql_suppliers = "CREATE TABLE {$prefix}suppliers (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            supplier_name varchar(255) NOT NULL,
            supplier_type varchar(20) DEFAULT 'registered',
            phone varchar(50) DEFAULT '',
            email varchar(120) DEFAULT '',
            address text,
            status varchar(20) DEFAULT 'active',
            created_by bigint(20) DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY restaurant_id (restaurant_id)
        ) $charset_collate;";

        /**
         * Purchases (bill header) - one row per supplier invoice
         */
        $sql_purchases = "CREATE TABLE {$prefix}purchases (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            supplier_id bigint(20) NOT NULL,
            invoice_no varchar(100) NOT NULL,
            invoice_date date DEFAULT NULL,
            total_amount decimal(14,2) NOT NULL DEFAULT 0.00,
            bill_file varchar(255) DEFAULT '',
            bill_original_name varchar(255) DEFAULT '',
            notes text,
            created_by bigint(20) DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY supplier_invoice (restaurant_id, supplier_id, invoice_no),
            KEY restaurant_id (restaurant_id)
        ) $charset_collate;";

        /**
         * Purchase lines - one row per item in a bill
         */
        $sql_purchase_items = "CREATE TABLE {$prefix}purchase_items (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            purchase_id bigint(20) NOT NULL,
            restaurant_id bigint(20) NOT NULL,
            inventory_item_id bigint(20) NOT NULL,
            quantity decimal(14,4) NOT NULL DEFAULT 0.0000,
            unit_cost decimal(14,2) NOT NULL DEFAULT 0.00,
            line_total decimal(14,2) NOT NULL DEFAULT 0.00,
            PRIMARY KEY (id),
            KEY purchase_id (purchase_id),
            KEY inventory_item_id (inventory_item_id)
        ) $charset_collate;";

        /**
         * Stocktake sessions (physical count)
         */
        $sql_stocktakes = "CREATE TABLE {$prefix}stocktakes (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'open',
            count_type varchar(20) NOT NULL DEFAULT 'opening',
            note varchar(255) DEFAULT '',
            created_by bigint(20) DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            finalized_by bigint(20) DEFAULT 0,
            finalized_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            KEY restaurant_id (restaurant_id)
        ) $charset_collate;";

        /**
         * Stocktake lines: one per item in a session
         */
        $sql_stocktake_lines = "CREATE TABLE {$prefix}stocktake_lines (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            stocktake_id bigint(20) NOT NULL,
            restaurant_id bigint(20) NOT NULL,
            inventory_item_id bigint(20) NOT NULL,
            system_qty decimal(14,4) NOT NULL DEFAULT 0.0000,
            counted_qty decimal(14,4) DEFAULT NULL,
            adjusted_qty decimal(14,4) NOT NULL DEFAULT 0.0000,
            PRIMARY KEY (id),
            KEY stocktake_id (stocktake_id)
        ) $charset_collate;";

        /**
         * Variant (add-on) recipe lines: extra ingredients used when a variant is selected
         */
        $sql_variant_recipes = "CREATE TABLE {$prefix}variant_recipes (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            menu_item_id bigint(20) NOT NULL,
            variant_name varchar(150) NOT NULL,
            inventory_item_id bigint(20) NOT NULL,
            quantity_required decimal(14,4) NOT NULL DEFAULT 0.0000,
            unit_id bigint(20) DEFAULT NULL,
            wastage_percent decimal(5,2) NOT NULL DEFAULT 0.00,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY menu_variant (restaurant_id, menu_item_id, variant_name)
        ) $charset_collate;";

        /**
         * Menu option groups: one menu item can have several groups
         * (group_type 'size' = pick one, priced per value; 'addon' = pick many, extra price)
         */
        $sql_option_groups = "CREATE TABLE {$prefix}menu_option_groups (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            menu_item_id bigint(20) NOT NULL,
            group_name varchar(150) NOT NULL,
            group_type varchar(20) NOT NULL DEFAULT 'size',
            is_required tinyint(1) NOT NULL DEFAULT 0,
            sort_order int(11) NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'active',
            PRIMARY KEY (id),
            KEY menu_item_id (restaurant_id, menu_item_id)
        ) $charset_collate;";

        /**
         * Menu option values: e.g. Half / Full (size, full price + recipe factor), Extra Cheese (addon, extra price)
         */
        $sql_option_values = "CREATE TABLE {$prefix}menu_option_values (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            group_id bigint(20) NOT NULL,
            menu_item_id bigint(20) NOT NULL,
            value_name varchar(150) NOT NULL,
            price decimal(10,2) NOT NULL DEFAULT 0.00,
            recipe_factor decimal(10,4) NOT NULL DEFAULT 1.0000,
            sort_order int(11) NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'active',
            PRIMARY KEY (id),
            KEY group_id (group_id)
        ) $charset_collate;";

        /**
         * Business hours for online ordering (one row per weekday)
         */
        $sql_business_hours = "CREATE TABLE {$prefix}business_hours (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            day_of_week tinyint(1) NOT NULL,
            open_time time DEFAULT NULL,
            close_time time DEFAULT NULL,
            is_closed tinyint(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY restaurant_day (restaurant_id, day_of_week)
        ) $charset_collate;";

        /**
         * Delivery areas set by admin, each with its own delivery charge (no VAT on delivery)
         */
        $sql_delivery_areas = "CREATE TABLE {$prefix}delivery_areas (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            area_name varchar(150) NOT NULL,
            charge decimal(10,2) NOT NULL DEFAULT 0.00,
            min_order decimal(10,2) NOT NULL DEFAULT 0.00,
            status varchar(20) NOT NULL DEFAULT 'active',
            PRIMARY KEY (id),
            KEY restaurant_id (restaurant_id)
        ) $charset_collate;";

        /**
         * Split payment lines: one bill can have several payments
         */
        $sql_payments = "CREATE TABLE {$prefix}payments (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            order_id bigint(20) NOT NULL,
            restaurant_id bigint(20) NOT NULL DEFAULT 0,
            method varchar(30) NOT NULL DEFAULT 'cash',
            amount decimal(10,2) NOT NULL DEFAULT 0.00,
            reference varchar(100) NOT NULL DEFAULT '',
            created_by bigint(20) NOT NULL DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY order_id (order_id)
        ) $charset_collate;";

        /**
         * Daily closing: one row per restaurant per day
         */
        $sql_closings = "CREATE TABLE {$prefix}day_closings (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            closing_date date NOT NULL,
            expected_cash decimal(10,2) NOT NULL DEFAULT 0.00,
            counted_cash decimal(10,2) NOT NULL DEFAULT 0.00,
            difference decimal(10,2) NOT NULL DEFAULT 0.00,
            net_total decimal(10,2) NOT NULL DEFAULT 0.00,
            note varchar(255) NOT NULL DEFAULT '',
            closed_by bigint(20) NOT NULL DEFAULT 0,
            closed_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY restaurant_day (restaurant_id, closing_date)
        ) $charset_collate;";

        /**
         * Expenses (rent, electricity, salary ...) for the Profit & Loss report
         */
        $sql_expenses = "CREATE TABLE {$prefix}expenses (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            expense_date date NOT NULL,
            category varchar(60) NOT NULL DEFAULT 'Other',
            note varchar(255) NOT NULL DEFAULT '',
            amount decimal(10,2) NOT NULL DEFAULT 0.00,
            created_by bigint(20) NOT NULL DEFAULT 0,
            created_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            KEY restaurant_date (restaurant_id, expense_date)
        ) $charset_collate;";

        /**
         * Payments made to suppliers
         */
        $sql_supplier_pay = "CREATE TABLE {$prefix}supplier_payments (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            supplier_id bigint(20) NOT NULL,
            amount decimal(12,2) NOT NULL DEFAULT 0.00,
            method varchar(30) NOT NULL DEFAULT 'cash',
            reference varchar(100) NOT NULL DEFAULT '',
            note varchar(255) NOT NULL DEFAULT '',
            paid_on date NOT NULL,
            created_by bigint(20) NOT NULL DEFAULT 0,
            created_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            KEY restaurant_supplier (restaurant_id, supplier_id)
        ) $charset_collate;";

        /**
         * Customer due (বাকি) and repayments
         */
        $sql_dues = "CREATE TABLE {$prefix}dues (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            customer_key varchar(190) NOT NULL,
            order_id bigint(20) NOT NULL DEFAULT 0,
            customer_name varchar(150) NOT NULL DEFAULT '',
            phone varchar(20) NOT NULL DEFAULT '',
            amount decimal(12,2) NOT NULL DEFAULT 0.00,
            note varchar(255) NOT NULL DEFAULT '',
            due_on date NOT NULL,
            created_by bigint(20) NOT NULL DEFAULT 0,
            created_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            KEY restaurant_customer (restaurant_id, customer_key)
        ) $charset_collate;";
        $sql_due_payments = "CREATE TABLE {$prefix}due_payments (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            customer_key varchar(190) NOT NULL,
            amount decimal(12,2) NOT NULL DEFAULT 0.00,
            method varchar(30) NOT NULL DEFAULT 'cash',
            reference varchar(100) NOT NULL DEFAULT '',
            paid_on date NOT NULL,
            created_by bigint(20) NOT NULL DEFAULT 0,
            created_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            KEY restaurant_customer (restaurant_id, customer_key)
        ) $charset_collate;";

        /**
         * Offers / happy hour
         */
        $sql_offers = "CREATE TABLE {$prefix}offers (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            name varchar(150) NOT NULL DEFAULT '',
            offer_type varchar(10) NOT NULL DEFAULT 'percent',
            get_qty int(11) NOT NULL DEFAULT 0,
            free_item_id bigint(20) NOT NULL DEFAULT 0,
            amount decimal(10,2) NOT NULL DEFAULT 0.00,
            days varchar(20) NOT NULL DEFAULT '',
            start_time time DEFAULT NULL,
            end_time time DEFAULT NULL,
            date_from date DEFAULT NULL,
            date_to date DEFAULT NULL,
            scope varchar(10) NOT NULL DEFAULT 'all',
            item_ids text,
            variant_ids text,
            is_active tinyint(1) NOT NULL DEFAULT 1,
            created_by bigint(20) NOT NULL DEFAULT 0,
            created_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            KEY restaurant_offers (restaurant_id)
        ) $charset_collate;";

        /**
         * Audit log: who changed what, and when
         */
        $sql_audit = "CREATE TABLE {$prefix}audit_log (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL DEFAULT 0,
            user_id bigint(20) NOT NULL DEFAULT 0,
            user_name varchar(150) NOT NULL DEFAULT '',
            action varchar(60) NOT NULL DEFAULT '',
            entity varchar(40) NOT NULL DEFAULT '',
            entity_id bigint(20) NOT NULL DEFAULT 0,
            details text,
            ip varchar(45) NOT NULL DEFAULT '',
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY restaurant_created (restaurant_id, created_at)
        ) $charset_collate;";

        /**
         * CRM: customers per restaurant (one row per mobile number)
         */
        $sql_customers = "CREATE TABLE {$prefix}customers (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            customer_name varchar(150) NOT NULL DEFAULT '',
            phone varchar(20) NOT NULL DEFAULT '',
            address text,
            notes text,
            last_order_at datetime DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY restaurant_phone (restaurant_id, phone)
        ) $charset_collate;";

        /**
         * Hotel rooms for room service (each room has its own private QR token)
         */
        $sql_rooms = "CREATE TABLE {$prefix}rooms (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            room_number varchar(20) NOT NULL,
            room_category varchar(50) NOT NULL DEFAULT '',
            floor varchar(20) NOT NULL DEFAULT '',
            room_token varchar(64) NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'active',
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY restaurant_room (restaurant_id, room_number),
            KEY room_token (room_token)
        ) $charset_collate;";

        /**
         * 13. Stock Movements / Ledger
         */
        $sql_stock_movements = "CREATE TABLE {$prefix}stock_movements (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            inventory_item_id bigint(20) NOT NULL,
            movement_type varchar(50) NOT NULL,
            quantity_in decimal(14,4) DEFAULT 0.0000,
            quantity_out decimal(14,4) DEFAULT 0.0000,
            unit_cost decimal(14,4) DEFAULT 0.0000,
            total_cost decimal(14,4) DEFAULT 0.0000,
            reference_type varchar(50) DEFAULT '',
            reference_id bigint(20) DEFAULT 0,
            note text,
            created_by bigint(20) DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY restaurant_id (restaurant_id),
            KEY inventory_item_id (inventory_item_id),
            KEY movement_type (movement_type),
            KEY reference_id (reference_id)
        ) $charset_collate;";

        /**
         * 14. Requisitions
         */
        $sql_requisitions = "CREATE TABLE {$prefix}requisitions (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            requested_by bigint(20) NOT NULL,
            requested_role varchar(80) DEFAULT '',
            department varchar(50) DEFAULT 'manager',
            request_type varchar(50) DEFAULT 'raw_material',
            priority varchar(20) DEFAULT 'normal',
            status varchar(30) DEFAULT 'pending',
            note text,
            approved_by bigint(20) DEFAULT 0,
            approved_at datetime DEFAULT NULL,
            issued_by bigint(20) DEFAULT 0,
            issued_at datetime DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY restaurant_id (restaurant_id),
            KEY requested_by (requested_by),
            KEY status (status)
        ) $charset_collate;";

        /**
         * 15. Requisition Items
         */
        $sql_requisition_items = "CREATE TABLE {$prefix}requisition_items (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            requisition_id bigint(20) NOT NULL,
            inventory_item_id bigint(20) NOT NULL,
            requested_qty decimal(14,4) DEFAULT 0.0000,
            approved_qty decimal(14,4) DEFAULT 0.0000,
            issued_qty decimal(14,4) DEFAULT 0.0000,
            unit_id bigint(20) DEFAULT 0,
            note text,
            PRIMARY KEY (id),
            KEY requisition_id (requisition_id),
            KEY inventory_item_id (inventory_item_id)
        ) $charset_collate;";

        /**
         * 16. Recipes
         */
        $sql_recipes = "CREATE TABLE {$prefix}recipes (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            menu_item_id bigint(20) NOT NULL,
            recipe_name varchar(255) DEFAULT '',
            serving_qty decimal(14,4) DEFAULT 1.0000,
            status varchar(20) DEFAULT 'active',
            created_by bigint(20) DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            KEY restaurant_id (restaurant_id),
            KEY menu_item_id (menu_item_id)
        ) $charset_collate;";

        /**
         * 17. Recipe Items
         */
        $sql_recipe_items = "CREATE TABLE {$prefix}recipe_items (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            recipe_id bigint(20) NOT NULL,
            inventory_item_id bigint(20) NOT NULL,
            quantity_required decimal(14,4) DEFAULT 0.0000,
            unit_id bigint(20) NOT NULL,
            wastage_percent decimal(7,2) DEFAULT 0.00,
            cost_snapshot decimal(14,4) DEFAULT 0.0000,
            PRIMARY KEY (id),
            KEY recipe_id (recipe_id),
            KEY inventory_item_id (inventory_item_id)
        ) $charset_collate;";

        /**
         * 18. Wastage
         */
        $sql_wastage = "CREATE TABLE {$prefix}wastage (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            inventory_item_id bigint(20) NOT NULL,
            quantity decimal(14,4) DEFAULT 0.0000,
            unit_id bigint(20) DEFAULT 0,
            reason varchar(255) DEFAULT '',
            reason_code varchar(50) DEFAULT '',
            note text,
            unit_cost decimal(14,2) DEFAULT 0.00,
            total_value decimal(14,2) DEFAULT 0.00,
            reject_reason varchar(255) DEFAULT '',
            status varchar(30) DEFAULT 'pending',
            reported_by bigint(20) DEFAULT 0,
            approved_by bigint(20) DEFAULT 0,
            approved_at datetime DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY restaurant_id (restaurant_id),
            KEY inventory_item_id (inventory_item_id),
            KEY status (status)
        ) $charset_collate;";

        // Execute all queries
        dbDelta( $sql_restaurants );
        dbDelta( $sql_staff );
        dbDelta( $sql_tables );
        dbDelta( $sql_categories );
        dbDelta( $sql_items );
        dbDelta( $sql_orders );
        dbDelta( $sql_order_items );
        dbDelta( $sql_kitchen_sessions );
        dbDelta( $sql_order_customers );
        dbDelta( $sql_inventory_categories );
        dbDelta( $sql_inventory_units );
        dbDelta( $sql_inventory_items );
        dbDelta( $sql_suppliers );
        dbDelta( $sql_purchases );
        dbDelta( $sql_purchase_items );
        dbDelta( $sql_stocktakes );
        dbDelta( $sql_stocktake_lines );
        dbDelta( $sql_variant_recipes );
        dbDelta( $sql_option_groups );
        dbDelta( $sql_option_values );
        dbDelta( $sql_business_hours );
        dbDelta( $sql_delivery_areas );
        dbDelta( $sql_customers );
        dbDelta( $sql_audit );
        dbDelta( $sql_payments );
        dbDelta( $sql_closings );
        dbDelta( $sql_expenses );
        dbDelta( $sql_supplier_pay );
        dbDelta( $sql_dues );
        dbDelta( $sql_due_payments );
        dbDelta( $sql_offers );

        $sql_leaves = "CREATE TABLE {$prefix}leaves (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            staff_id bigint(20) NOT NULL,
            leave_type_id varchar(16) NOT NULL DEFAULT '',
            start_date date NOT NULL,
            end_date date NOT NULL,
            days int(11) NOT NULL DEFAULT 1,
            note varchar(255) DEFAULT '',
            created_by bigint(20) NOT NULL DEFAULT 0,
            created_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            KEY restaurant_leaves (restaurant_id, staff_id)
        ) $charset_collate;";
        dbDelta( $sql_leaves );

        $sql_salary = "CREATE TABLE {$prefix}salary_payments (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            staff_id bigint(20) NOT NULL,
            period_start date NOT NULL,
            period_end date NOT NULL,
            gross decimal(12,2) NOT NULL DEFAULT 0.00,
            deduction decimal(12,2) NOT NULL DEFAULT 0.00,
            net decimal(12,2) NOT NULL DEFAULT 0.00,
            paid_by bigint(20) NOT NULL DEFAULT 0,
            paid_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            KEY restaurant_salary (restaurant_id, staff_id)
        ) $charset_collate;";
        dbDelta( $sql_salary );

        $sql_att = "CREATE TABLE {$prefix}attendance (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            staff_id bigint(20) NOT NULL,
            work_date date NOT NULL,
            check_in datetime NOT NULL,
            check_out datetime DEFAULT NULL,
            source varchar(10) NOT NULL DEFAULT 'self',
            note varchar(255) DEFAULT '',
            PRIMARY KEY (id),
            KEY restaurant_att (restaurant_id, staff_id, work_date)
        ) $charset_collate;";
        dbDelta( $sql_att );

        // add-on prices that depend on the pizza size: one row per add-on value and size
        $sql_addon_price = "CREATE TABLE {$prefix}addon_size_prices (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            restaurant_id bigint(20) NOT NULL,
            menu_item_id bigint(20) NOT NULL,
            value_id bigint(20) NOT NULL,
            size_label varchar(150) NOT NULL,
            price decimal(10,2) NOT NULL DEFAULT 0.00,
            PRIMARY KEY (id),
            KEY restaurant_addon (restaurant_id, menu_item_id, value_id)
        ) $charset_collate;";
        dbDelta( $sql_addon_price );
        dbDelta( $sql_rooms );
        dbDelta( $sql_stock_movements );
        dbDelta( $sql_requisitions );
        dbDelta( $sql_requisition_items );
        dbDelta( $sql_recipes );
        dbDelta( $sql_recipe_items );
        dbDelta( $sql_wastage );

        self::seed_inventory_units();
    }

    private static function seed_inventory_units() {
        global $wpdb;

        $table = $wpdb->prefix . 'qrrs_inventory_units';
        $defaults = [
            [ 'Kilogram', 'kg', 'weight', 'g', 1000 ],
            [ 'Gram', 'g', 'weight', 'g', 1 ],
            [ 'Liter', 'l', 'volume', 'ml', 1000 ],
            [ 'Milliliter', 'ml', 'volume', 'ml', 1 ],
            [ 'Piece', 'pcs', 'count', 'pcs', 1 ],
            [ 'Packet', 'pkt', 'count', 'pkt', 1 ],
            [ 'Box', 'box', 'count', 'box', 1 ],
        ];

        foreach ( $defaults as $unit ) {
            $exists = $wpdb->get_var(
                $wpdb->prepare( "SELECT id FROM $table WHERE unit_code = %s", $unit[1] )
            );

            if ( $exists ) {
                continue;
            }

            $wpdb->insert(
                $table,
                [
                    'unit_name'         => $unit[0],
                    'unit_code'         => $unit[1],
                    'unit_type'         => $unit[2],
                    'base_unit_code'    => $unit[3],
                    'conversion_factor' => $unit[4],
                    'status'            => 'active',
                    'created_at'        => current_time( 'mysql' ),
                ],
                [ '%s', '%s', '%s', '%s', '%f', '%s', '%s' ]
            );
        }
    }
}