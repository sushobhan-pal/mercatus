# `core.catalog` — Decision File

**Status:** 5a Implemented (2026-11-30; approved 2026-11-11). 5b Approved (2026-11-30).
**Phase / position:** Phase 3, modules 5a (products) and 5b (discovery) in ROAD-3. 5b's parts are marked "5b (discovery)" in each section, and its decisions start at CTL-30. They're approved the same way before 5b starts.
**Branch:** `core.catalog` (5a, merged as #18); `core.catalog-5b` (5b)
**Depends on:** `core.store` (module 4)
**Implements master rules:** ROAD-3 row 5a, SCOPE-2 (Catalog: vendor ownership of WooCommerce products, the availability projection, media ownership and quotas, moderation basics), SCOPE-3 (Mercatus's offer block on store pages), CAT-1, CAT-5, ARCH-9, ARCH-10, ARCH-12 (price and stock copies, projection sync, the nightly reconciler), ARCH-13 (the Products, Media and Moderation screens), API-1, API-2 (Vendor products & offers, Media, and the 5a part of Catalog), API-3 (coalesced projection rebuilds), DATA-1, DATA-2 (`catalog_products`, `vendor_offers`, `offer_locations`, `inventory_balances`, `inventory_movements`, `media_ownership`, `offer_availability`), DRY-2 (the projection runner), PLAT-3 (L2 groups `mercatus_offers` and `mercatus_availability`, L3 headers on the public catalog reads), PLAT-5, PLAT-7, PLAT-9, PLAT-10, PLAT-11, SEC-2, SEC-3, SEC-4, SEC-7 (product rich text, the MIME and SVG policy), SEC-8, STO-12, TEST-2, TEST-3 row 6 (the 5a half); for 5b: ROAD-3 row 5b, SCOPE-2 (category-scoped attributes, the facet projection), SCOPE-3 (Mercatus's catalog block), CAT-2, CAT-3, CAT-4, CAT-5 (the facet, search and count reads), ARCH-3 (Core's `CatalogSearchPort`), ARCH-9 (the catalog block), ARCH-13 (the Attributes screen), API-2 (the rest of Catalog, and the attribute administration endpoints), DATA-2 (`categories`, `attributes`, `attribute_values`, `category_attribute_maps`, `catalog_facets`, and the new `product_specifications`, `catalog_search` and `catalog_facet_counts`), PLAT-3 (L2 groups `mercatus_facets` and `mercatus_categories`), PLAT-10 (the `GET /catalog/offers` and schema rows), PLAT-11, SEC-7 (vendors' new values as plain text), TEST-1 Layer 3 (`CatalogSearchPortConformanceTrait`), TEST-3 row 6 (the 5b half), and ROAD-3's Phase 3 exit gate

Rules for this file (P-4, DRY-4): cite master IDs instead of restating them, never contradict the master document, and give each decision made here a local ID using the module's short code (for example `KER-1`). If this module needs a master rule changed, the master document changes first.

Local IDs use the code `CTL`, since `CAT` is the master document's own prefix.

---

## 1. Scope
- **In:**
  - **Catalog products and offers (CAT-1, DATA-2):**
    - a catalog product for each WooCommerce product a vendor creates, with its type (CTL-19) and its governance state (CTL-5);
    - the vendor's offer, with its prices (CTL-22) and status; one active offer per product in Free (CAT-1);
    - the offer at the vendor's default location (`offer_locations`), the only location in Free (STO-4).
  - **The marketplace's own products,** which join the catalog as the marketplace's offers (CTL-23).
  - **Inventory:** balances per offer, variation and location as the source of truth for stock, the append-only movement journal, and `PATCH /me/offers/{id}/inventory` (CTL-6).
  - **The WooCommerce product adapter (ARCH-12):** content lives in the WooCommerce product, written through CRUD, and Mercatus writes WooCommerce's price and stock copies (CTL-1, CTL-2).
  - **The vendor product endpoints (API-2):** list, create, read, change and trash, plus publish and unpublish actions, which master v2.12 adds (API-1, CTL-18).
  - **Moderation basics (SCOPE-2):** optional review of new products, and take-downs (CTL-20).
  - **The shared taxonomy:** vendors choose categories, and may create tags and attribute values (CTL-21).
  - **SKUs unique per seller** (CTL-26).
  - **Media (API-2, SEC-7):** image uploads with the MIME and SVG policy, ownership and quotas (CTL-14, CTL-24), and setting the store's logo and banner (STO-12).
  - **The availability projection (CAT-5)** and the shared projection runner (DRY-2), updated at once by a vendor's own edits (ARCH-12, CTL-9).
  - **Outside edits and drift (ARCH-12):** changes made through WooCommerce are adopted, and a nightly reconciler catches what the hooks missed (CTL-11, CTL-12).
  - **Products follow their store:** they're visible and purchasable only while their store is open (CTL-13).
  - **The storefront:**
    - a products block on the store page;
    - `GET /catalog/offers` for one store and `GET /catalog/products/{id}/offers` (CTL-15);
    - a "Sold by" line on WooCommerce's product pages and lists (CTL-16).
  - **`GET /catalog/categories`** for the category picker (CTL-17).
  - **Dashboard screens (ARCH-13):** Products and Media for vendors, and Moderation (CTL-20).
  - **Multilingual support (PLAT-11):** vendors write and translate their own products, and one offer and one stock serve every translation (CTL-25).
  - **The catalog seeder step and its query ceilings (PLAT-10),** and the end-to-end specs.
- **Out:**
  - **5b (discovery):**
    - the category index (`categories`), Tier 2 attributes, `category_attribute_maps`, `catalog_facets` and facet counts (CAT-2 to CAT-4);
    - the category schema and attribute-terms endpoints, the catalog block and the implementation of `CatalogSearchPort`;
    - search, category and attribute filters on `GET /catalog/offers`. Searching near a place (CAT-6) was listed here too; it's Pro's (CTL-43).
  - **`core.orders`:** checkout reservations (`inventory_reservations`, ORD-1) and the single stock deduction (`StockSingleDeductionTest`). Until then, WooCommerce's own stock reduction for an order is adopted as an outside change (CTL-11).
  - **`core.shipping` and `core.tax`:** shipping classes, and a product's tax status and class. Products keep WooCommerce's defaults until those modules add the fields.
  - **Later:**
    - downloadable products and PDF uploads, decided together (CTL-19, CTL-24);
    - up-sells and cross-sells, purchase notes, and a vendor's preview of an unpublished product's page;
    - moving a product between the marketplace and a vendor (CTL-23).
  - **Pro:** SPMV, multi-location stock and prices, location promotions, variable-weight selling, the Bookings, Subscriptions and Auctions integrations, the bulk importer, catalog cloning and advanced product rules (SCOPE-2).
- **Increments (ROAD-1):**
  1. **Products, offers and inventory:**
     - the tables, the WooCommerce adapter and `CatalogPolicy`;
     - the vendor endpoints and actions, prices with scheduled sales, tags and attribute values, SKUs, and moderation;
     - the projection runner, with a vendor's own edits updating the projection at once;
     - the Products and Moderation screens.
  2. **Media:** image uploads, the MIME and SVG policy, quotas, product images, the store's logo and banner, and the Media screen.
  3. **Storefront and sync:**
     - adopting outside edits and the marketplace's own products, the nightly reconciler, and products that follow their store;
     - the store page's products block, the public catalog endpoints and the "Sold by" line;
     - multilingual support, with vendors' translations;
     - the seeder step and ceilings, and the end-to-end specs.
- **5b (discovery):**
  - **In:**
    - **The category index (CAT-3):** `categories` holds WooCommerce's product categories with a materialized path, depth and leaf flag, kept in step with WooCommerce (CTL-30). `GET /catalog/categories` reads it, with the same response (CTL-17).
    - **Tier 2 attributes (CAT-2, CTL-31):** filtering and specification attributes in `attributes` and `attribute_values`, never `pa_*` taxonomies, and `category_attribute_maps`, which give a category branch its allowed and required attributes (CTL-33). They come in four types (CTL-37). Administrators and managers holding `attributes.manage` manage them, and vendors may add values (CTL-38).
    - **Specifications:** the product form shows the attributes the product's categories allow, and the vendor fills them in. The values live in `product_specifications` (CTL-36), and publishing needs the required ones (CTL-39).
    - **Facets (CAT-4):** `catalog_facets`, a projection built with the availability rows (CTL-32). Counts are precomputed per category and approximate otherwise (CTL-41), and shared variation attributes filter too (CTL-42).
    - **Search:** Core's `CatalogSearchPort` over the projections (ARCH-3, CAT-5, CTL-34). `GET /catalog/offers` opens to the whole catalog (CTL-15): text (CTL-40), a category branch, attributes and a price range, with facet counts.
    - **Endpoints (API-2):** `GET /catalog/categories/{id}/schema` and `GET /catalog/attributes/{id}/terms`, and the attribute administration endpoints master v2.13 added (CTL-35).
    - **The catalog block** on a Catalog page (CTL-44), and the dashboard's Attributes screen.
    - **Multilingual (PLAT-11):** translated categories (CTL-30), and attributes and values (CTL-45).
    - **The seeder's 5b part, PLAT-10's catalog ceilings and `HundredThousandProductFacetBenchmarkTest`,** and an end-to-end spec.
  - **Out:**
    - External search engines, synonyms and typo tolerance: Pro's Advanced Catalog, behind `CatalogSearchPort` (`ExternalSearchPortConformanceTest`).
    - WooCommerce's shop, category and layered-navigation pages stay WooCommerce's (SCOPE-3). Mercatus's catalog lives in its own block.
    - Searching near a place: Pro's Multi-Location (CTL-43).
    - **Later:** free-text attributes (CTL-37), and filtering without page reloads (CTL-44).
  - **Increments:**
    4. **Categories and attributes:** the category index, Tier 2 attributes, values and category maps, the schema and terms endpoints, the Attributes screen, specifications in the product form and in WooCommerce's product editor, vendors' new values, and the publishing check.
    5. **Facets and search:** `catalog_facets` and the precomputed counts, the search text, `CatalogSearchPort`, `GET /catalog/offers` for the whole catalog with filters and facets, the variation filters, and the catalog block.
    6. **Multilingual, scale and end to end:** translated attributes and values, the seeder's 5b part, the ceilings, the facet benchmark and the end-to-end spec.

## 2. Data
- **`catalog_products` (DATA-2):** one row per product.
  - Columns:
    - `woo_product_id`: the WooCommerce product, in its original language (CTL-25);
    - `scope`: `vendor`, or `marketplace` for the marketplace's own products (CTL-23);
    - `owner_vendor_id`: whose content it is (CTL-1), `0` for the marketplace's own;
    - `product_type`: `simple` or `variable` (CTL-19); DATA-2's other types are Pro's;
    - `status` (CTL-5) and `status_reason`, the latest rejection or take-down reason (CTL-20);
    - `primary_category_id`: the first WooCommerce category chosen (its term ID);
    - `created_at`, `updated_at`, `version` (CTL-7).
  - Keys as DATA-2: PK `id`; UNIQUE `woo_product_id`; INDEX `(scope, status, product_type)`; INDEX `(primary_category_id, status)`.
- **`vendor_offers` (DATA-2):** one row per product and seller, with one active per product in Free.
  - Columns:
    - `catalog_product_id`, and `vendor_id` (`0` for the marketplace's own offers, CTL-23);
    - `status`: `active`, `paused` or `deleted`;
    - the prices (CTL-22): `base_price` (the regular price), `sale_price`, `sale_starts_at` and `sale_ends_at`;
    - `created_at`, `updated_at`, `version`.
  - Keys as DATA-2: PK `id`; UNIQUE `(catalog_product_id, vendor_id)`; INDEX `(vendor_id, status)`.
- **`offer_variations` (new; CTL-22, master v2.12):** a variable product's prices, one row per variation.
  - Columns: `vendor_offer_id`, `variation_id`, the same price columns as the offer, `status`, `version`.
  - Keys: PK `id`; UNIQUE `(vendor_offer_id, variation_id)`.
- **`offer_locations` (DATA-2):** the offer at its seller's default location: `vendor_offer_id`, `location_id`, `status`. Free has no local overrides (CAT-1). Keys as DATA-2.
- **`fulfilment_locations` (core.store's table):** this module adds the marketplace's own default location (`vendor_id` `0`), made from WooCommerce's store address (CTL-23).
- **`inventory_balances` (DATA-2):** one row per offer, variation (`0` for a simple product) and location.
  - Columns: `manage_stock`, `quantity` (`DECIMAL(20,6)`, whole numbers in Free), `stock_status` (`instock`, `outofstock`, `onbackorder`), `backorders` (`no`, `notify`, `yes`), `updated_at`, `version`.
  - Keys as DATA-2: PK `id`; UNIQUE `(vendor_offer_id, variation_id, location_id)`.
- **`inventory_movements` (DATA-2):** append-only, with no free text (SEC-7).
  - Columns: `movement_uuid`, `balance_id`, `delta`, `quantity_after`, `reason` (`initial`, `set`, `adjust`, `order`, `outside`, `reconcile`), `actor_id`, `created_at`.
  - Keys as DATA-2: PK `id`; UNIQUE `movement_uuid`; INDEX `(balance_id, created_at)`.
- **`media_ownership` (DATA-2):** one row per vendor upload.
  - Columns: `attachment_id`, `vendor_id`, `file` (relative to the uploads folder), `mime`, `bytes` (the original plus its generated sizes), `width`, `height`, `created_at`.
  - Keys as DATA-2: PK `attachment_id`; INDEX `(vendor_id, created_at DESC)`.
  - `GET /me/media` reads only this table.
- **`offer_availability` (DATA-2):** the projection every Mercatus list reads (CTL-9).
  - Rows: every offer has one for the product as a whole (`variation_id` `0`), which lists read; a variable product adds one per variation. Rows exist in every state except `deleted`, and `is_purchasable` says whether buyers may buy it.
  - Columns:
    - `vendor_offer_id`, `variation_id`, `location_id`, `catalog_product_id`, `vendor_id`;
    - `status` (the state the vendor sees, CTL-5), `is_purchasable`, `effective_price` and the price range, the stock status and quantity;
    - the name and SKU, for the vendor's search and the SKU rule (CTL-26);
    - `card`: JSON with each language's name, link and image, and the store's name and link;
    - `geo_cell`, `latitude`, `longitude`, `updated_at`, `version` (the product's).
  - Keys as DATA-2. Lists and the SKU rule also need their own indexes: a store's offers newest first and by price, a vendor's products newest first, and SKUs by seller. Those are fixed during implementation against the scale data, as STO-17's were.
- **WooCommerce data:**
  - Products, variations, categories, tags, attributes and attachments are WooCommerce's and WordPress's, written only through CRUD and WordPress's own APIs (G-DB-4).
  - Mercatus writes WooCommerce's regular and sale prices, sale dates, stock quantity, stock status, "manage stock" and backorders as copies, through CRUD setters (ARCH-12).
  - Tags and attribute values that vendors create are WordPress terms (CTL-21). A product's translations are WooCommerce products of their own, linked through the multilingual plugin (CTL-25).
- **Seeder slice:** §9.
- **5b (discovery):**
  - **`categories` (DATA-2, CTL-30):** `category_id` (the WooCommerce term, in the original language), `parent_id`, `path` (its ancestors' IDs and its own, such as `/12/45/301/`), `depth`, `is_leaf`, `sort_order`, `name`, `slug`, `i18n` (each language's term, name and slug), `updated_at`, `version` (moved on when its map changes, CTL-33). Keys as DATA-2.
  - **`attributes` (DATA-2):** `slug`, `name`, `i18n` (each language's name, CTL-45), `type` (`select`, `multiselect`, `number` or `boolean`, CTL-37), `unit`, `is_filterable`, `woo_attribute_id` (the shared variation attribute it mirrors, or `0`, CTL-42), `sort_order`, `created_at`, `updated_at`, `version`. Keys as DATA-2.
  - **`attribute_values` (DATA-2):** `attribute_id`, `slug`, `name`, `i18n` (CTL-45), `term_id` (the WooCommerce term it mirrors, or `0`, CTL-42), `created_by` (the vendor who added it, or `0`, CTL-38), `sort_order`, `created_at`. Keys as DATA-2.
  - **`category_attribute_maps` (DATA-2, CTL-33):** `category_id`, `category_path`, `attribute_id`, `is_required`, `sort_order`. Keys as DATA-2.
  - **`catalog_facets` (DATA-2, CTL-32):** one row per product, attribute value and location, in every state but `deleted`, like the availability rows: `catalog_product_id`, `attribute_id`, `value_id`, `numeric_value`, `location_id`, `is_purchasable`, `updated_at`. DATA-2 makes it the category filter index too: a product's categories are rows under the reserved attribute `0`, whose values are category IDs. Keys as DATA-2.
  - **`product_specifications` (new; CTL-36, master v2.13):** a product's Tier 2 values, one row per catalog product, attribute and value: `catalog_product_id`, `attribute_id`, `value_id` (`0` for a number), `numeric_value` (`DECIMAL(20,6)`, for a number), `updated_at`. Keys: PK `id`; UNIQUE `(catalog_product_id, attribute_id, value_id)`; INDEX `(attribute_id, value_id)`.
  - **`catalog_search` (new; CTL-40, master v2.13):** one row per catalog product and language: `catalog_product_id`, `language`, `text` (the name, SKU, category names and specification values in that language), `updated_at`. Keys: PK `id`; UNIQUE `(catalog_product_id, language)`; FULLTEXT `(text)`.
  - **`catalog_facet_counts` (new; CTL-41, master v2.13):** for each category (`0` for the whole catalog), the number of purchasable products in its branch with each attribute value, and each number attribute's lowest and highest value: `category_id`, `attribute_id`, `value_id`, `product_count`, `min_value`, `max_value`, `updated_at`. Keys: PK `id`; UNIQUE `(category_id, attribute_id, value_id)`.
  - Further indexes are fixed during implementation against the scale data, as 5a's were.

## 3. Settings
Changed by an administrator only:
- `core.catalog.review_new_products`: whether a vendor's new product waits for review before it's published (CTL-20). Default: off.
- `core.catalog.upload_max_mb`: the largest image a vendor may upload (CTL-24). Default: 5.
- `core.catalog.vendor_media_quota_mb`: each vendor's total media space, generated sizes included (CTL-24). Default: 500.
- `core.catalog.show_sold_by`: whether WooCommerce's product pages and lists show "Sold by" (CTL-16). Default: on.
- **5b (discovery):**
  - `core.catalog.catalog_page`: the page showing the catalog block (CTL-44). Set on the first wp-admin load after activation, as the store list page is (STO-10).

## 4. API
Routes follow API-1 through the route pipeline (IDN-21). A product's `{id}` is its WooCommerce product ID, or one of its translations' IDs (CTL-3, CTL-25).
- **The vendor (`tenant`):**
  - `GET /me/products`: the vendor's products, newest first, with cursors, a status filter, and a search by the start of the name or by SKU. It reads the projection (CAT-5).
  - `POST /me/products`: creates a draft. `Idempotency-Key` is required, since it sets stock (PLAT-7, G-SEC-3).
  - `GET /me/products/{id}`: every field, translations included, read through WooCommerce CRUD (CAT-5 allows reading one product to edit it), with one ETag (CTL-7).
  - `PATCH /me/products/{id}` (`If-Match`): content, prices, categories, tags, images, attributes, variations and translations.
    - New tags and attribute values are created on the way (CTL-21).
    - `translations` holds the text in each other language (CTL-25).
    - Images must be the vendor's own media (CTL-14).
    - Fields such as `vendor_id`, `owner_vendor_id`, `status`, `scope` and `woo_product_id` are never read from the body (SEC-3, TM-9).
  - `DELETE /me/products/{id}`: moves the product to the trash (CTL-5).
  - `POST /me/products/{id}/publish` and `POST /me/products/{id}/unpublish` (API-1; master v2.12).
  - `PATCH /me/offers/{id}/inventory` (`If-Match`, the product's ETag): sets or adjusts stock per variation (CTL-6).
  - `POST /me/media` (a multipart upload), `GET /me/media` (newest first, with cursors) and `DELETE /me/media/{id}`, where `{id}` is the attachment ID.
  - `PATCH /me/store` (core.store's route) gains `logo_id` and `banner_id`, which must be the vendor's own media (STO-12, CTL-14).
- **Public:**
  - `GET /catalog/offers?store={store}`: one store's purchasable offers, newest first or by price, with cursors (CTL-15).
  - `GET /catalog/products/{id}/offers`: a product's purchasable offers, the marketplace's own included (CTL-23).
  - `GET /catalog/categories?parent_id=X`: one level of the category tree, with a name search (CTL-17).
  - These send PLAT-3's L3 headers and a list ETag (PLAT-9).
- **Administrators, and managers holding `products.moderate` (CTL-20; master v2.12):**
  - `GET /products`, filtered by status and vendor, and `GET /products/{id}`;
  - `POST /products/{id}/approve`, `POST /products/{id}/reject` and `POST /products/{id}/take-down`, the last two with a reason.
- **Not found (SEC-4, TM-3, TM-4):** another vendor's product, offer or media, the marketplace's own products for vendors, and a product the public can't see, are 404.
- **Idempotency:** only `POST /me/products` requires a key; every other `POST` accepts one (IDN-9).
- **5b (discovery):**
  - **Public:**
    - `GET /catalog/categories?parent_id=X` reads the index (CTL-30) and adds `depth`; `has_children` comes from the leaf flag.
    - `GET /catalog/categories/{id}/schema`: the attributes mapped to the category's branch, each with its type, unit and whether it's required, and the first values of each select (CAT-3, CTL-33).
    - `GET /catalog/attributes/{id}/terms?search=&cursor=`: an attribute's values, searched by the start of their names, with cursors (CAT-3).
    - `GET /catalog/offers`: `store` becomes optional, and without it the list covers the whole catalog, the marketplace's own products included (CTL-15, CTL-23). New parameters:
      - `search` (CTL-40) and `category` (a branch);
      - `attributes`, keyed by attribute ID: value IDs, any of which matches, or a `min` and `max` for a number; every attribute given must match. Shared variation attributes filter through their linked attributes (CTL-42);
      - `min_price` and `max_price`;
      - `orderby` gains `relevance`, the default with a search, beside `id` (newest) and `price`.
    - Its response gains `facets`: counts by attribute and value, each number attribute's range, and whether the counts are approximate (CAT-4, CTL-41).
    - Ceilings as PLAT-10. The schema and terms reads send L3 headers too (PLAT-3, since master v2.13).
  - **The vendor:**
    - `GET` and `PATCH /me/products/{id}` carry `specifications`, keyed by attribute ID: value IDs or, for a select or multi-select, new values' names, created on the way (CTL-38); or a number (CTL-36, CTL-37).
    - `PATCH` merges them by attribute: an attribute given is set, after checking it against the schema of the product's categories (CTL-33), and `null` removes it.
    - `POST /me/products/{id}/publish` refuses a product missing required attributes, naming them (CTL-39).
  - **Administrators, and managers holding `attributes.manage` (CTL-38; master v2.13, CTL-35):**
    - `GET /attributes` (with a search and cursors) and `POST /attributes`; `GET`, `PATCH` and `DELETE /attributes/{id}`;
    - `GET /attributes/{id}/values` (with a search, cursors, and who added each), `POST /attributes/{id}/values`, `PATCH` and `DELETE /attributes/{id}/values/{value_id}`, and `POST /attributes/{id}/values/{value_id}/merge`, into another value of the same attribute;
    - `GET` and `PUT /categories/{id}/attributes` (`If-Match`, the category's version): the attributes a category maps, and whether each is required.

## 5. Events and hooks
- **Events emitted (KER-8):**
  - `catalog.product.created`, `.updated`, `.submitted`, `.published`, `.unpublished`, `.approved`, `.rejected`, `.taken_down`, `.trashed`, `.restored` and `.deleted`;
  - `catalog.inventory.adjusted`;
  - `catalog.media.uploaded` and `catalog.media.deleted`;
  - `catalog.term.created` (CTL-21).
  - Payloads carry IDs, versions and the names of changed fields, never free text such as a rejection reason (SEC-7).
- **Audit entries:** each event above, with outside changes marked as such (CTL-11).
- **Emails (`WC_Email`):** the vendor hears when a product is approved, rejected or taken down (CTL-20).
- **Events consumed:**
  - `store.store.visibility_changed` and `store.store.status_changed`: the store's products follow (CTL-13), on the bulk lane, coalesced per vendor.
  - `store.store.updated`: cards carry the store's name and link, so a change to either rebuilds the store's cards on the bulk lane.
- **Bulk-lane work of its own:**
  - projection rebuilds after outside edits, coalesced per product (`offer_proj:{id}`, API-3);
  - the start and end of scheduled sales (CTL-22);
  - adopting the marketplace's existing products after activation (CTL-23).
- **WordPress and WooCommerce hooks used:**
  - product and variation saves, stock changes, status changes, trashing, restoring and deleting, for outside edits (CTL-11);
  - changes to WooCommerce's store address, for the marketplace's location (CTL-23);
  - `wc_product_has_unique_sku` and `woocommerce_get_product_id_by_sku` (CTL-26);
  - `woocommerce_is_purchasable` and `woocommerce_variation_is_purchasable`, so a store that closes stops selling at once (CTL-13);
  - WooCommerce's template hooks and WordPress's block hooks for "Sold by" (CTL-16);
  - the multilingual plugin's documented API for translations (CTL-25).
- **Filters:** none of its own. ARCH-8 point 6 names no catalog decision point.
- **5b (discovery):**
  - **Events emitted:** `catalog.attribute.created`, `.updated` and `.deleted`; `catalog.attribute_value.created` (with the vendor, when a vendor adds one, CTL-38), `.updated`, `.merged` and `.deleted`; `catalog.category_map.updated`. Payloads carry IDs, never names (SEC-7).
  - **Audit entries:** each event above.
  - **Bulk-lane work:**
    - a moved category reindexes its subtree, then rebuilds its products' facets in batches, coalesced per category (CTL-30);
    - a merged or deleted value, or a deleted attribute, rebuilds the products that had it, in batches (CTL-36, CTL-38);
    - the counts of the categories whose products' facets changed, coalesced per category (CTL-41).
    - A product's facets and search text are rebuilt with its rows (CTL-32, CTL-40).
  - **WordPress and WooCommerce hooks used:**
    - `created_product_cat`, `edited_product_cat` and `delete_product_cat`, and the multilingual plugin's term translations (CTL-30);
    - `set_object_terms`, for a product's categories changed outside Mercatus (CTL-11);
    - `woocommerce_attribute_added`, `woocommerce_attribute_updated` and `woocommerce_attribute_deleted`, and the term hooks of `pa_*` taxonomies, for the linked variation filters (CTL-42);
    - WooCommerce's product data tabs, for the Specifications tab (CTL-36).

## 6. UI
- **Dashboard (ARCH-13):**
  - **Products,** for vendors:
    - the list, with status tabs, search and stock;
    - the product form: details, price and sale, inventory, images, categories, tags, attributes and variations, weight and dimensions;
    - picking or creating tags and attribute values (CTL-21);
    - a language switcher for translations when a multilingual plugin is active (CTL-25);
    - publish and unpublish, and the reason when a product was rejected or taken down.
  - **Media,** for vendors: the library, uploads with progress, deleting, and the space used against the quota.
  - **Store:** the logo and banner pickers arrive (STO-12).
  - **Moderation,** for administrators and managers holding `products.moderate`: pending products, with approve, reject and take down (CTL-20).
  - Every screen has loading, empty and error states (VEN-19).
- **Storefront (ARCH-9):**
  - A `mercatus/store-products` block on the store page, server-rendered from the projection and paged with cursors.
  - The "Sold by" line on WooCommerce's pages (CTL-16). WooCommerce's shop and category pages stay WooCommerce's (SCOPE-3).
- **Language:** CTL-25.
- **5b (discovery):**
  - **Dashboard:**
    - **Attributes,** for administrators and managers holding `attributes.manage` (CTL-38): attributes and their values, with renaming, merging and deleting values (the ones vendors added marked), each name in every language (CTL-45), and the category branches that allow or require each attribute.
    - **The product form** gains Specifications: the schema of its categories, with required attributes marked (CTL-39), new values typed into a select (CTL-38), and values that no longer apply marked for removal (CTL-36).
  - **WooCommerce's product editor:** a Specifications tab, where administrators edit any product's values; the marketplace's own products get theirs there (CTL-23, CTL-36).
  - **Storefront:** the `mercatus/catalog` block on a Catalog page (CTL-44): a search box, the category tree, filters with counts, results with "Sold by" (CTL-16), and the next page, rendered on the server from the projections (CAT-5).

## 7. Extension seams
- **Product types:** `product_type` already allows Pro's booking, subscription and auction types. A product-type contract lets Pro add a type's fields and rules without changing Core.
- **Downloads:** downloadable products and PDF uploads arrive together, with a private upload path (CTL-19, CTL-24).
- **SPMV:** offers are keyed by product and seller, and "one active offer per product" is one rule, which Pro's SPMV replaces (CAT-1). `owner_vendor_id` keeps content ownership apart from selling (CTL-1).
- **Locations:** balances and offer rows are keyed by location, so Pro's Multi-Location adds rows without touching the default one. The effective price takes the location, so Pro can add overrides (CAT-1, CTL-22).
- **Search:** `CatalogSearchPort` (5b, and Pro's external adapters) reads the same projection.
- **Media quotas:** the quota comes from one contract, so Pro's Memberships can give each plan its own.
- **The projection runner:** 5b's facets and Pro's projections reuse it (DRY-2).
- **Store page blocks:** the products block joins core.store's blocks; `core.reviews` adds its own.
- **5b (discovery):**
  - **Search engines:** `CatalogSearchPort` (ARCH-3). Core searches its projections; Pro's Advanced Catalog swaps in external engines, which index from the same events. Before any adapter exists, `CatalogQuery` gains the store, a price range, number ranges and the sort, and `CatalogSearchResult` each number attribute's range.
  - **Attribute types:** a type contract, so Pro can add types (such as dates or colour swatches) without changing Core (CTL-37).

## 8. Tests
- **TEST-3 row 6, the 5a half:**
  - unit: `EffectivePriceResolverTest` and `CatalogPolicyTest`;
  - integration: `WooProductCrudAdapterTest`, `OfferAvailabilityProjectionSyncTest`, `ProjectionDriftReconcilerTest` and `MediaOwnershipQuotaTest`;
  - security: `ProductMassAssignmentOwnershipTest` and `MediaCrossVendorDeleteTest`.
  - 5b brings the rest: `TwoTierAttributePolicyTest`, `MaterializedCategoryPathTest`, `CatalogFacetIndexQueryTest` and `HundredThousandProductFacetBenchmarkTest`.
- **Added by the threat model:**
  - `UploadMimeSvgPolicyTest` (TM-29): an SVG, a PHP file named as an image and a polyglot file are refused, and an accepted image is stored without its metadata.
  - `VendorRichTextSanitizationTest` (TM-28) gains product descriptions in every language, and the names of tags and attribute values that vendors create.
- **SEC-8 (TEST-2, TM-11):** `WooCommerceProductRestAccessTest`. A vendor can't create, change or delete products through WooCommerce's REST API, or upload through WordPress's media endpoint.
- **Identity:** `IdorActorMatrixTest` gains the product, offer, media and moderation routes (TEST-2).
- **Extra:**
  - `ProductLifecycleTest`: CTL-5's states and the actions between them.
  - `ProductModerationTest` (CTL-20): review on and off, reasons, the vendor's emails, and a taken-down product going back through review.
  - `VendorCreatedTermTest` (CTL-21): new tags and values are plain text, matched against existing ones and audited.
  - `ScheduledSaleProjectionTest` (CTL-22): the projection and WooCommerce's copies switch when a sale starts and ends.
  - `MarketplaceProductAdoptionTest` (CTL-23): existing and new products without a vendor become the marketplace's, at its location.
  - `MultilingualProductTest` and `VendorProductTranslationTest` (CTL-25): with WPML and with Polylang, a product's translations share one offer and one stock, and a vendor's translation creates and links the translated product.
  - `SkuUniquePerSellerTest` (CTL-26): two vendors may share a SKU, one seller can't use it twice, and lookups by SKU prefer the marketplace's product and never guess between vendors.
  - `InventoryMovementJournalTest`: every stock change writes exactly one movement, and a stale `If-Match` changes nothing.
  - `OutsideEditAdoptionTest`: an administrator's price, stock and status changes in WooCommerce, and WooCommerce's stock reduction for an order, update the offer, balance and projection (CTL-11).
  - `ProductVisibilityFollowsStoreTest`: hiding, suspending and reopening a store hides and shows its products, and sales stop at once (CTL-13).
  - `ProductEndpointContractTest`, `MediaEndpointContractTest`, `SoldByLineTest` and `CatalogSeedStepTest`.
- **JS (Vitest):** the Products screen, the product form, and the Media and Moderation screens.
- **End to end (Playwright):** a vendor creates a variable product with images and publishes it. It appears on their store page and on its WooCommerce page with "Sold by", and a buyer can add it to the cart. Suspending the vendor hides it.
- **Threat model:**

  | Threat | Tests |
  |---|---|
  | TM-3, TM-4 | `IdorActorMatrixTest`, `MediaCrossVendorDeleteTest` |
  | TM-5, TM-6 | `IdorActorMatrixTest` (the moderation routes), `ProductModerationTest` |
  | TM-9 | `ProductMassAssignmentOwnershipTest` |
  | TM-11 | `WooCommerceProductRestAccessTest` |
  | TM-28 | `VendorRichTextSanitizationTest` |
  | TM-29 | `UploadMimeSvgPolicyTest`, `MediaOwnershipQuotaTest` |
  | TM-38 | `StorefrontEdgeCacheHeaderTest`, with the public catalog reads added |
- **5b (discovery):**
  - **TEST-3 row 6, the 5b half:**
    - unit: `TwoTierAttributePolicyTest` (CAT-2: what's Tier 1 and Tier 2, and that a Tier 2 attribute never becomes a `pa_*` taxonomy) and `MaterializedCategoryPathTest` (paths, depths, leaves and moves);
    - integration: `CatalogFacetIndexQueryTest` (filters, branches and counts read only the projections, with no `wp_postmeta` or `wp_term_relationships` joins);
    - scale: `HundredThousandProductFacetBenchmarkTest`.
  - **Contract (TEST-1 Layer 3):** `CatalogSearchPortConformanceTrait`, which Core's search passes and Pro's adapters will (`ExternalSearchPortConformanceTest`, row 14).
  - **Added by the threat model:** `VendorRichTextSanitizationTest` (TM-28) gains the values vendors add (CTL-38).
  - **Extra:**
    - `CategoryIndexSyncTest` (CTL-30): new, renamed, moved and deleted categories, and translated ones with WPML and with Polylang.
    - `ProductSpecificationsTest` (CTL-36, CTL-37): each type's values, the schema checks, setting and removing by attribute, values left from earlier categories, and the Specifications tab.
    - `RequiredAttributesTest` (CTL-39): publishing refused with the missing attributes named, drafts allowed, and a requirement added later.
    - `AttributeAdministrationTest` (CTL-38): the endpoints and `attributes.manage`, merging and deleting values, and the products rebuilt.
    - `VendorCreatedAttributeValueTest` (CTL-38): new values are plain text, matched against existing ones ignoring case, and audited.
    - `CatalogFullTextSearchTest` (CTL-40): words in any order, short words, relevance, and each language's text.
    - `FacetCountsTest` (CTL-41): precomputed counts follow changes, and approximate counts are marked.
    - `VariationAttributeFilterTest` (CTL-42): linked attributes and values follow WooCommerce, and only purchasable variations count.
    - `AttributeTranslationTest` (CTL-45): names in each language, with WPML and with Polylang.
    - `CategorySchemaEndpointTest`, `AttributeTermsEndpointTest`, `CatalogSearchEndpointTest` and `CatalogBlockTest` (CTL-44).
    - `IdorActorMatrixTest` gains the attribute routes, and `StorefrontEdgeCacheHeaderTest` the schema and terms reads.
  - **JS (Vitest):** the Attributes screen and the Specifications section.
  - **End to end:** an administrator maps an attribute to a category; a vendor fills it in, adds a new value and publishes; a buyer searches the catalog, filters by the category and the value, and finds the product.

## 9. Scale
- **Seeder slice:** `database/seeders/steps/core.catalog.php` creates, through WooCommerce CRUD (KER-12):
  - PLAT-10's 5,000 WooCommerce product categories, which 5b's step then indexes;
  - 100,000 products: 99,000 spread unevenly over the 2,000 seeded vendors, so a few hold thousands, and 1,000 of the marketplace's own (CTL-23); about a fifth are variable, with 3 to 5 variations each, and some SKUs repeat across vendors (CTL-26);
  - one offer per product, with its balances, movements and projection rows, and a few small images per vendor.
  - PLAT-10's 300,000 offers need several sellers per product, which is Pro's SPMV, so Pro's seeder step adds the rest. Master v2.12 says so in PLAT-10.
- **Target ceilings (Mercatus's own queries), fixed during implementation:**
  - One page of a store's products (the block, and `GET /catalog/offers?store=`): 0 warm, 1 cold.
  - `GET /catalog/products/{id}/offers`: 0 warm, 1 cold.
  - One page of `GET /me/products`, and of `GET /products`: 1.
  - Saving a product, its SKU check included: fixed, whatever the number of products. WooCommerce's own queries aren't counted.
  - A WooCommerce product list, with "Sold by" and the purchasability check: 0 warm and 1 cold for the whole page.
  - The reconciler: a fixed number per batch.
  - PLAT-10's `GET /catalog/offers` row (24 items with facets) is 5b's gate.
- **5b (discovery):**
  - **Seeder:** indexes the 5,000 categories; makes PLAT-10's 2,000 Tier 2 attributes with their values; maps each top-level branch to a few dozen of them; gives every product its specification values; then builds the facets.
  - **Ceilings:** PLAT-10's rows: `GET /catalog/offers` with 24 items and facets, 0–1 warm and at most 3 cold; `GET /catalog/categories/{id}/schema`, 0 warm and at most 2 cold. Also a page of terms (0 warm, 1 cold) and a product's facet rebuild (a fixed number). `HundredThousandProductFacetBenchmarkTest` runs the filter and count queries on the full data set.

## 10. Decisions
- **CTL-1 Ownership (SEC-8, G-SEC-7).**
  - A vendor's rights over a product come from Mercatus's rows: the offer for selling it, and `owner_vendor_id` for its content. In Free both name the same seller.
  - `post_author` is set to the vendor's user, for WooCommerce and other plugins, but never decides anything.
  - Vendors gain no WooCommerce capability. They change products only through Mercatus's endpoints, which call WooCommerce CRUD once `CatalogPolicy` allows it.
- **CTL-2 What lives where (ARCH-12).**
  - Content lives in the WooCommerce product: names, descriptions, SKUs, images, categories, tags, attributes, variations, weight and dimensions.
  - Prices live in the offer and stock in the balances. WooCommerce's price and stock fields are copies, which Mercatus writes.
  - Descriptions are vendor rich text, cleaned on save with SEC-7's allow-list (STO-5, TM-28). The allow-list moves from core.store into a shared `RichText` class, so both modules use one list. Names and SKUs are plain text.
- **CTL-3 Product IDs.**
  - In every path and response, a product's `id` is its WooCommerce product ID, and a variation's is its WooCommerce variation ID. A catalog product and its WooCommerce product are one to one (DATA-2's UNIQUE `woo_product_id`), and API clients already hold WooCommerce IDs from the cart and the Store API.
  - The catalog product's own ID stays internal. Offers keep their own IDs, and media use attachment IDs (`media_ownership`'s primary key).
- **CTL-4 `CatalogPolicy` (IDN-14).** The third `ResourcePolicy`, covering products, offers and media.
  - The public reads a product only when buyers may see it (CTL-13).
  - A vendor reads and changes their own products, offers and media. The marketplace's own products aren't any vendor's (CTL-23).
  - Administrators, and managers holding a new `products.moderate` permission, read any product and moderate vendors' products (CTL-20).
  - Anyone else gets 404 (SEC-4).
- **CTL-5 A product's life (API-1).**
  - **Product states:**
    - `draft` → `pending` (only when review applies, CTL-20) → `approved`;
    - `rejected` and `taken_down`, each with a reason the vendor sees;
    - `trashed`, and `deleted`.
  - **The offer** is `active` or `paused`. Publishing activates it, and unpublishing pauses it without another review.
  - Buyers see a product only when it's approved, its offer is active and its store is open (CTL-13).
  - **Trash:**
    - `DELETE` trashes the WooCommerce product. An administrator can restore it from WooCommerce's trash, and it comes back as a draft, as WordPress restores posts.
    - Nothing is removed from Mercatus's tables. A product deleted for good is marked `deleted`, so orders can still point at its offer.
- **CTL-6 Inventory (CAT-1, DATA-1).**
  - One balance per offer, variation and the default location. Quantities are exact decimals, and whole numbers in Free.
  - "Manage stock", stock status and backorders work as they do in WooCommerce, and are copied to it.
  - Every change writes a movement with the new quantity, in the same transaction; a balance never changes without one.
  - `PATCH /me/offers/{id}/inventory` sets a quantity or adjusts it by a delta.
- **CTL-7 One version per product (PLAT-9).** Any change to a product, its translations, its offer, its prices or its stock bumps `catalog_products.version`. One ETag therefore covers the product form in every language, and `PATCH /me/offers/{id}/inventory` checks the same one, as STO-17 does for a store and its location.
- **CTL-8 Writes and transactions (ARCH-10, G-BND-6).**
  - WooCommerce writes run first, outside the transaction. Mercatus's rows, the projection rows, the audit entry and the event then commit together.
  - A failure in between leaves a WooCommerce product marked as Mercatus's, which the reconciler finishes or trashes (CTL-12).
- **CTL-9 The availability projection (CAT-5, DRY-2).**
  - One shared projection runner rebuilds a product's rows from Mercatus's tables and the product's WooCommerce content, writes only what changed, and bumps the product's revision (PLAT-5).
  - A vendor's own change rebuilds the rows in the same request (ARCH-12). Outside changes rebuild them on the bulk lane, coalesced per product.
  - The card holds everything a list renders (names, links, the image and its sizes, the store's name and link). Lists therefore never instantiate `WC_Product` or read `wp_postmeta` (ARCH-9, G-DB-1).
- **CTL-10 Caching (PLAT-3, PLAT-5).**
  - Offers, and the map from WooCommerce products to offers, are cached in `mercatus_offers`. Pages of the projection are cached in `mercatus_availability`. Each is keyed by the product's or the store's revision.
  - Public reads send PLAT-3's L3 headers; `/me/*` sends `private, no-cache`.
- **CTL-11 Outside edits are adopted (ARCH-12).**
  - These update the offer, the balance and the projection, with an audit entry and a movement marked `outside` or `order`:
    - an administrator's changes in wp-admin;
    - changes through WooCommerce's REST API or another plugin;
    - WooCommerce reducing stock for an order, until `core.orders` takes that over.
  - Status changes are adopted too: publishing approves and publishes, trashing trashes, and turning a published product into a draft, pending or private takes it down. Mercatus then applies the WooCommerce status its own rules give (CTL-13).
  - Mercatus marks its own CRUD writes, so they aren't adopted back.
- **CTL-12 The nightly reconciler (ARCH-12).**
  - It walks every catalog product in batches by ID and compares WooCommerce's prices, stock and status, and the projection, with Mercatus's rows. It adopts what the hooks missed (CTL-11) and repairs projection rows.
  - It finishes or trashes a WooCommerce product that Mercatus started but didn't finish (CTL-8). Any other WooCommerce product with no catalog product becomes the marketplace's (CTL-23). A catalog product whose WooCommerce product is gone is marked `deleted`.
  - Each batch costs a fixed number of queries, and the health check reports what the last run fixed.
- **CTL-13 Products follow their store (STO-2, STO-13).**
  - A vendor's product is visible and purchasable only while its store is active and public. A store that's still hidden, or suspended or closed, sells nothing.
  - The WooCommerce status follows Mercatus's state:

    | Mercatus | WooCommerce |
    |---|---|
    | `draft`, `rejected` | `draft` |
    | `pending` | `pending` |
    | `approved`, offer active, store open | `publish` |
    | `approved` otherwise, `taken_down` | `private` |
    | `trashed` | `trash` |

  - A store change updates its products on the bulk lane, in batches. Until a batch finishes, the purchasability hooks already refuse the store's products, so sales stop at once.
- **CTL-14 Media ownership (SEC-7, STO-12).**
  - Every vendor upload gets its `media_ownership` row in the same request.
  - A product's images, a variation's image, and the store's logo and banner must be the vendor's own media. Otherwise the request fails with 422, without saying whose the attachment is.
  - core.store checks the logo and banner through a `MediaOwnership` contract this module implements, so core.store doesn't depend on core.catalog.
  - Deleting an image also removes it from the vendor's products and store, and refreshes their cards.
- **CTL-15 Public catalog reads in 5a (API-2).**
  - In 5a, `GET /catalog/offers` needs `store`: it lists one store's purchasable offers, newest first or by price. 5b opens it to the whole catalog, with search, filters and facets, and dropping the requirement then breaks no client.
  - `GET /catalog/products/{id}/offers` lists a product's purchasable offers, one in Free.
  - Both read the projection and the cache (CTL-9, CTL-10).
- **CTL-16 "Sold by" (SCOPE-3).**
  - WooCommerce's product pages and product lists show "Sold by {store}", linking to the store page:
    - in classic themes through WooCommerce's template hooks;
    - in block themes through a `mercatus/sold-by` block, which WordPress's block hooks place after the product title.
  - The marketplace's own products name the site, without a link (CTL-23).
  - `core.catalog.show_sold_by` turns it off.
  - A list loads its products' stores in one query, together with the purchasability check (CTL-13).
- **CTL-17 Categories in 5a (CAT-3).**
  - Products use WooCommerce's categories and tags.
  - Until 5b builds the category index, `GET /catalog/categories?parent_id=X` reads one level of WooCommerce's categories, with a name search. 5b swaps the source behind the same response.
- **CTL-18 Master v2.12.** These needed the master document changed before approval; master v2.12 made them (merged 2026-11-11):
  - **API-2:**
    - the product actions `POST /me/products/{id}/publish` and `POST /me/products/{id}/unpublish`, since API-1 forbids generic status patching;
    - the moderation endpoints (CTL-20).
  - **DATA-2:** `offer_variations`; **DATA-1:** optional prices may be `NULL` (CTL-22).
  - **CAT-1:** the marketplace's own products use the same model, with the marketplace as seller `0` at its own default location, and their order lines get a child order of their own (CTL-23).
  - **PLAT-3:** `GET /catalog/products/{id}/offers` joins the public reads that send L3 headers (CTL-10).
  - **PLAT-10:** the 300,000 seeded offers come with Pro's SPMV, and Core seeds one offer per product.

- **CTL-19 Product types (OQ-1).**
  - Free sells simple and variable products, each physical or virtual (a virtual product needs no shipping). A variable product has at most 100 variations.
  - Downloadable products come later, together with PDF uploads (CTL-24): their files need a private upload path, which media ownership doesn't have.
  - DATA-2's booking, subscription and auction types stay Pro's.
- **CTL-20 Moderation (OQ-2).**
  - **Review:** `core.catalog.review_new_products`, off by default, sends a vendor's new product to review when they first publish it. Once a product is approved, later edits and republishing need no review.
  - **Moderators:** administrators, and managers holding `products.moderate`.
    - They approve or reject pending products, take down any vendor's product, and approve a taken-down product again.
    - Rejecting and taking down need a reason, which the vendor sees (`status_reason`).
  - A product that was taken down goes back through review when its vendor publishes it again, whatever the setting.
  - The vendor gets an email (`WC_Email`) when a product is approved, rejected or taken down.
  - **Endpoints,** which master v2.12 adds to API-2: `GET /products` (filtered by status and vendor), `GET /products/{id}`, `POST /products/{id}/approve`, `POST /products/{id}/reject` and `POST /products/{id}/take-down`.
  - The marketplace's own products aren't moderated: administrators manage them in WooCommerce (CTL-23).
- **CTL-21 Categories, tags and variation attributes (OQ-3).**
  - Administrators manage categories, and the shared variation attributes (such as Size and Color), in WooCommerce.
  - **Vendors:**
    - choose a product's categories;
    - pick existing tags or create new ones;
    - pick a shared attribute's values or add new ones;
    - may give one product variation attributes of its own.
  - **New tags and values:**
    - plain text, matched against the existing ones (ignoring case) before a new one is created through WordPress's term API;
    - audited with the vendor who created them (`catalog.term.created`); administrators rename, merge or delete them in WooCommerce;
    - created in the product's original language. Translating shared terms is the marketplace's job, in the multilingual plugin (CTL-25).
- **CTL-22 Prices (OQ-4).**
  - A regular price, plus an optional sale price with an optional start and end. The sale price must be lower than the regular price, and the end later than the start.
  - Simple products keep them on the offer; variable products keep them per variation, in `offer_variations`. Master v2.12 adds that table to DATA-2, and lets DATA-1's optional prices (a sale price, or a draft's missing price) be `NULL`.
  - Publishing needs a regular price, which may be zero.
  - The effective price is the sale price while the sale runs, and the regular price otherwise. A variable product's row carries its lowest and highest effective prices. The resolver also takes the location, for Pro's overrides (CAT-1).
  - When a sale starts or ends, a delayed bulk-lane event (`available_at`) rebuilds the product's projection rows. WooCommerce's copies include the sale dates, so WooCommerce's own pages agree.
- **CTL-23 The marketplace's own products (OQ-5).**
  - A WooCommerce product that no vendor created through Mercatus is the marketplace's: a `marketplace` catalog product (`owner_vendor_id` `0`) with the marketplace's offer (`vendor_id` `0`) at the marketplace's default location.
  - That location (`fulfilment_locations`, `vendor_id` `0`) is made from WooCommerce's store address, and follows it when it changes.
  - **Adoption:** when Mercatus is activated, existing products are adopted on the bulk lane in batches, by the reconciler's walk (CTL-12). From then on, new ones are adopted when they're saved (CTL-11).
  - **Management:** administrators manage them in WooCommerce. With no store to follow, they're visible whenever they're published.
  - **Listing:**
    - Mercatus's lists and API include them, and "Sold by" names the site (CTL-16);
    - `GET /catalog/offers?store=` can't list them in 5a, since they have no store; 5b's catalog-wide lists do.
  - **Orders:** their lines get a child order of their own, like any vendor's, so ORD-2's single code path and ORD-3's totals hold; they earn no vendor anything. Master v2.12 records this model in CAT-1. (The OQ-5 option first said these lines would stay in the parent order, which ORD-2 and ORD-3 don't allow; the child order was chosen on 2026-11-11.)
  - Moving a product between the marketplace and a vendor isn't in 5a.
- **CTL-24 Uploads (OQ-6).**
  - **Images only:** JPEG, PNG, GIF and WebP, plus AVIF where the server can process it. SVG is refused (SEC-7, TM-29).
  - The type is read from the file's content, never its name, and the stored file gets that type's extension.
  - Every image is re-encoded without its metadata (camera, GPS location), which also drops anything hidden in the file. An animated GIF keeps only its first frame.
  - **Limits:** `core.catalog.upload_max_mb` (5) per file and `core.catalog.vendor_media_quota_mb` (500) per vendor, generated sizes included.
  - **PDFs** come later, decided together with downloadable products (CTL-19), whose files are their likeliest use. A note for then: WordPress renders a PDF's preview with Ghostscript, which must never run on vendors' files.
- **CTL-25 Product translations (OQ-7).**
  - **One family:** one catalog product, one offer and one stock serve every translation of a product.
    - Mercatus maps each translation to the original, and accepts a translation's WooCommerce ID wherever a product ID goes (CTL-3).
    - It keeps the translations' price and stock copies in step.
  - **Vendors translate their own products in the dashboard.** When a multilingual plugin is active, the product form has a language switcher, and `GET` and `PATCH /me/products/{id}` carry `translations`, keyed by language.
    - **Translated:** the name, short description, description and slug, and each variation's description.
    - **Shared:** prices, stock, SKUs, images, weight and dimensions. Categories, tags and attribute values show their own translations (CTL-21).
  - **Creating translations:** Mercatus creates and links them through the plugin's documented API (WPML with WooCommerce Multilingual, or Polylang), through the `Multilingual` adapter (VEN-15), never as a hard dependency (PLAT-11).
    - Translations made in the plugin's own tools are adopted as outside edits (CTL-11).
  - **A translation follows its original:** the same status, moderation and store (CTL-5, CTL-13). Its text is vendor rich text, cleaned like the original's (TM-28).
  - Cards carry each language's name, link and image, so lists show the visitor's language, falling back to the original.
  - Store profiles keep one language per store (STO-16).
- **CTL-26 SKUs (OQ-8).**
  - A SKU is unique per seller, with the marketplace counting as one seller.
  - Mercatus answers WooCommerce's `wc_product_has_unique_sku` check from the projection, which holds every product's and variation's SKU with its seller. Errors never name the other product.
  - **Lookups by SKU alone** (`wc_get_product_id_by_sku()`, which WooCommerce's CSV importer uses): Mercatus's answer to `woocommerce_get_product_id_by_sku` is the marketplace's own product if there is one, the only match if just one seller uses the SKU, and nothing if several vendors do. An administrator's import therefore never updates a vendor's product by accident.
  - Mercatus's own lookups always know the seller.

- **CTL-27 Products, offers and inventory (increment 1).**
  - **Code:** `src/Catalog/` (Domain, Application, Infrastructure, Api), with the seven tables' migrations in `database/migrations/core.catalog/`. The endpoints reach the commands through the Application port `CatalogDirectory`; `CatalogFields` re-exports the domain's limits (ARCH-2).
  - **Shared kernel (DRY-2):**
    - `Shared\Money\Decimal`: exact decimals held as a scaled integer, never a float; values stay below a trillion, so a sum of two stays in PHP's integer range.
    - `Shared\Projection\ProjectionRunner` and its `Projector` contract: a rebuild writes only the rows that changed. Inside a command it leaves the revision to the caller, which bumps it after commit.
    - Bulk-lane events may wait for a later time (`DomainEvent::$availableAt`, a new optional argument to `EventPublisher::publish()`); a critical event never waits. Scheduled sales use it (CTL-22).
    - `Infrastructure\Content\RichText` holds SEC-7's one allow-list for store and product descriptions (CTL-2).
  - **Write order (CTL-8):** creating and changing content writes WooCommerce first, and a creation that can't be recorded is deleted again at once. State actions and stock changes commit Mercatus first and then write WooCommerce's status or stock copy: there WooCommerce holds only a copy, so a failed write leaves nothing for the reconciler to adopt as an outside edit, only a copy to re-apply.
  - **Projection rows:** every list reads them. Its indexes: `vendor_products` and `vendor_status_products` for a vendor's list, and `sku_vendor` (SKU first) for the SKU rule and lookups by SKU alone. The moderators' list reads `catalog_products` through a `(scope, status, id)` index and joins the product rows.
  - **WooCommerce copies:** prices include the price active now (`set_price()`), so a sale's start or end also changes WooCommerce's own price when the delayed event arrives. Trashing uses WooCommerce's trash, so an administrator can restore the product.
  - **Shared attributes:** their labels are read by ID (`wc_get_attribute()`). The tests found that `wc_attribute_label()` only knows the attributes WooCommerce registered when the request started.
  - **SKU rule (CTL-26):** until the marketplace's own products join the projection in increment 3, the rule finds them in WooCommerce's SKU data, leaving vendors' products out.
  - **Changes:** a change's `variations` is the complete list; changing `attributes` needs `variations` in the same request. Stock is whole numbers, below zero only with backorders. Publishing needs a regular price, or an enabled variation with one (CTL-22).
  - **Categories (CTL-17):** `GET /catalog/categories` reads one level through WordPress's term query, with a cursor added to its clauses, so a multilingual plugin's language filter still applies. Whether each category has children costs one more query per page.
  - **Moderation (CTL-20):** the permission `products.moderate`, three `WC_Email`s built on core.vendor's vendor email, and the Moderation screen.
  - **Dashboard (ARCH-13):** Products (list, new product, product form with variations, categories, tags, prices and sale dates, and the stock form) and Moderation (the queue, with a reason for rejecting and taking down). The API helper sends an Idempotency-Key, made once per new product.
  - **Tests:**
    - TEST-3 row 6 so far: `EffectivePriceResolverTest`, `CatalogPolicyTest`, `WooProductCrudAdapterTest`, `OfferAvailabilityProjectionSyncTest` and `ProductMassAssignmentOwnershipTest`.
    - Also `ProductLifecycleTest`, `ProductInputTest`, `DecimalTest`, `ProjectionRunnerTest`, `ProductEndpointContractTest`, `InventoryMovementJournalTest`, `ProductModerationTest`, `VendorCreatedTermTest`, `ScheduledSaleProjectionTest`, `SkuUniquePerSellerTest` and `WooCommerceProductRestAccessTest` (SEC-8), with product text added to `VendorRichTextSanitizationTest`, and Vitest for the new screens.
    - `IdorActorMatrixTest` now requests each tenant route's resource from another store for real, and expects 404.
  - **Not yet:** media and images (increment 2); adopting outside edits, the reconciler, products following store changes, the storefront's block and public catalog reads, "Sold by", translations, the seeder, the ceilings and the end-to-end specs (increment 3).

- **CTL-28 Media and images (increment 2).**
  - **Code:** the contracts `Contracts\Media\MediaOwnership` (core.store checks the logo and banner through it, CTL-14) and `MediaQuota` (each vendor's space, the seam Pro's Memberships can replace), the Application port `MediaDirectory`, and `MediaLibrary`, `ImageSanitizer` and `MediaRepository`. `media_ownership` (migration 0008) also keeps the thumbnail's path, so `GET /me/media` reads only that table.
  - **An upload, in order:**
    - the size limit, then room for the file as sent;
    - the type from its content, among those this server can write;
    - at most 25 megapixels, read from the header before anything is decoded. Decoding takes about 4 bytes a pixel, twice while a photo is turned, so this keeps GD within WordPress's 256 MB image memory, and it refuses a small file that would decode to gigabytes;
    - a copy re-encoded, with GD where it can and otherwise Imagick with its profiles stripped. A JPEG is first turned upright from its EXIF orientation, since that is metadata too;
    - stored through `wp_handle_sideload()` with only its real type allowed, and one extension: dots in the name become hyphens. The attachment's author is the vendor's user;
    - its sizes made, then room checked again with every size counted, the original WordPress keeps of a scaled image included. If it doesn't fit, everything is deleted;
    - the row, `catalog.media.uploaded` and the audit entry, in one transaction.
  - **Refusals:** 400 `mercatus_media_upload_failed`, 413 `mercatus_media_too_large` (`max_bytes` or `max_pixels`), 415 `mercatus_media_type_refused` (`types`), 422 `mercatus_media_quota_exceeded` (`quota_bytes`, `used_bytes`), and 404 `mercatus_media_unknown` (SEC-4).
  - **Deleting has one path,** WordPress's `delete_attachment` hook, so an image deleted in WordPress's media library is forgotten like one deleted in the dashboard.
    - The vendor's products drop it first: their image, gallery and variations' images. Each product's version moves on, `catalog.product.updated` is published, and its cards are rebuilt to show the next image.
    - Then the row goes, with `catalog.media.deleted`, which core.store handles by clearing the logo or banner.
    - `DELETE /me/media/{id}` answers with the deleted image.
  - **Beyond Section 4:** `GET /me/media/{id}`, so the store form can show the current logo and banner, since the store carries only their IDs. Product list items gain `image`, from the card.
  - **Idempotency:** uploads accept a key (IDN-9). The request hash now includes each uploaded file's SHA-256, so the same key with another file gets 422 (PLAT-7).
  - **`/me`:** the `media` section gives the space used, the quota, the largest upload and the accepted types. The space used is cached per vendor, under a revision that uploads and deletions bump.
  - **Policy (CTL-4):** a vendor's images are theirs and their staff's alone. Administrators and moderators manage images in WordPress's media library; through the API they get 404.
  - **OpenAPI:** an operation with a binary field is documented as `multipart/form-data`.
  - **Dashboard (ARCH-13):** the Media screen (the library, uploads one at a time with each file's state, deleting after a confirmation, and the space used), a picker that can upload too, product images (a main image and a gallery, up to 20), each variation's image, and the store's logo and banner. The API helper takes a `FormData` body.
  - **Tests:**
    - `UploadMimeSvgPolicyTest`: SVG and scripts refused whatever their names, metadata and anything appended removed, photos turned upright, one extension, and the pixel limit.
    - `MediaOwnershipQuotaTest`, `MediaCrossVendorDeleteTest` and `MediaEndpointContractTest`, a media resource in `IdorActorMatrixTest`, the media case in `CatalogPolicyTest`, a multipart case in `OpenApiGeneratorTest`, and Vitest for the Media screen and the image fields.
  - **Not yet (increment 3):** adopting outside edits, the reconciler, products following store changes, the storefront's block and public catalog reads, "Sold by", translations, the seeder, the ceilings and the end-to-end specs.

- **CTL-29 Storefront and sync (increment 3).**
  - **Outside edits (CTL-11):**
    - Hooks: WooCommerce's product and variation saves, stock changes, status changes (a new post's excepted), and deletions. Adoption waits for a WooCommerce save to end (`woocommerce_before_product_object_save` and `_after_`), since its hooks fire before the product's type and meta are stored.
    - Between `woocommerce_can_reduce_order_stock` (or `_restore_`) and `woocommerce_reduce_order_stock` (or `_restore_`), stock movements are `order`; otherwise `outside`. Only differences are recorded.
    - Status: publishing approves and publishes (a pending product gets its approval email), trashing trashes, a restored product comes back as a draft with its offer paused, and a vendor's product leaving `publish` is taken down. The marketplace's own products keep the status their administrators chose.
    - The adapter's "Mercatus is writing" flag is process-wide, so a second kernel in one request, as a test suite's activation leaves, never adopts Mercatus's own writes.
  - **One refresh event:** `catalog.product.refresh`, coalesced on `offer_proj:{id}`, rebuilds a product's rows after an outside edit and at a sale's start or end. It re-applies the price copies, a vendor's product's status, and stock only where WooCommerce differs, so it never overwrites a checkout's own decrement. A WooCommerce copy that fails after a command committed (CTL-27) queues it instead of failing the request.
  - **The marketplace's own products (CTL-23):**
    - A new one is adopted on the bulk lane (`catalog.product.adopt`), once a multilingual plugin has had the chance to link it as a translation.
    - Their location is vendor 0's default location, made from WooCommerce's store address and kept in step with it (`Stores::marketplaceLocation()`).
    - The SKU rule still reads their SKUs from WooCommerce, which holds them before the walk adopts them.
  - **Reconciler (CTL-12):**
    - Nightly, through one Action Scheduler cron action at 03:00. The kernel now fires `mercatus_activated` after activation's migrations; the catalog schedules the action then and starts the first walk, which adopts the marketplace's existing products.
    - Two walks of 100 at a time on the bulk lane: the catalog's products (adopted with `reconcile` movements, rows rebuilt, a missing WooCommerce product marked `deleted`), then WooCommerce's products the catalog doesn't know (an unrecorded Mercatus product older than ten minutes is trashed; the rest are adopted).
    - The `catalog.reconciler` health check reads the last run's report, and warns when none finished in two days.
  - **Products follow their store (CTL-13):** a store's visibility or status change, or a new name or slug, queues `catalog.store.follow`, coalesced per vendor, so a newer change restarts the walk. Batches of 100 of the vendor's products (index `owner_id`, migration 0009) get their WooCommerce status and rows. The purchasability check reads the store itself, so sales stop at once.
  - **Public reads (CTL-15):**
    - `GET /catalog/offers?store=` lists newest first by catalog ID, or by the lowest price (indexes `store_newest` and `store_price`, migration 0010). `GET /catalog/products/{id}/offers` is 404 when buyers may not see the product.
    - Buyers see no stock counts, SKUs or states.
    - A store's pages are cached under its vendor's revision (`catalog-vendor:{id}`). The projector bumps it when it writes rows and again once the command has committed, since there's no after-commit hook.
  - **Storefront:**
    - `mercatus/store-products` sits between the store header and its details, sortable and paged.
    - "Sold by" (CTL-16): `woocommerce_single_product_summary` (6) and `woocommerce_after_shop_loop_item_title` (7) in classic themes; in block themes, `hooked_block_types` places `mercatus/sold-by` after `core/post-title` in WooCommerce's product templates only.
    - A list's products load together on `the_posts`: one query joining their rows with their stores' status, then the cache under each product's revision. A row from the cache reads its store's openness from the store; a remembered row is checked against its revision, and the query's store status answers only once.
  - **Translations (CTL-25):**
    - The `Multilingual` adapter gains product methods, through WPML's documented hooks and Polylang's functions. `GET` and `PATCH /me/products/{id}` carry `language` and `translations`.
    - Mercatus creates a translation through WooCommerce CRUD, marked `_mercatus_original` with its variations, and links it through the plugin. After every change it copies the shared content, copies and status to each translation, making or removing variations to match.
    - A translation's ID stands for its family's catalog product everywhere: the commands, the storefront (a second query for translated pages) and the SKU rule (translations share the SKU).
    - Edits on a translation, and orders of it, are adopted into the family's offer and stock.
    - Cards carry `i18n` names and links, and buyers' lists use the visitor's language.
  - **Seeder and ceilings (§9):**
    - The step makes what §9 lists: categories three levels deep, and vendor n gets a share proportional to 1/n.
    - Ceilings, fixed against the 1% data set: a store's page and a product's offers 0 warm and 1 cold; a vendor's list 1; the moderators' 2, since they read the products and then their rows; a product save 55, its 49 queries including WooCommerce's CRUD on Mercatus's behalf; a WooCommerce product list with "Sold by" 0 warm and 1 cold; a reconciler batch of 100 at 1,100.
    - The gate now counts only queries from Mercatus's own code, not a scenario's, and drops its query log between timing runs.
  - **End to end:** `catalog.spec.js` follows §8. After the suspension, adding to the cart is refused at once, and the product's page goes once the walk has run, which the spec starts through `/wp-cron.php`. The e2e site turns off WooCommerce's "coming soon" mode.
  - **Fixed on the way:** uploads load wp-admin's file includes, which REST requests don't, and the variation fields have readable labels.
  - **Tests:** `OutsideEditAdoptionTest`, `MarketplaceProductAdoptionTest`, `ProjectionDriftReconcilerTest`, `ProductVisibilityFollowsStoreTest`, `CatalogOffersEndpointTest`, `SoldByLineTest`, the catalog reads in `StorefrontEdgeCacheHeaderTest`, `VendorProductTranslationTest` and `MultilingualProductTest` (with WPML and with Polylang, through fakes of their APIs), `CatalogSeedStepTest`, `CatalogScenarios`, `catalog.spec.js`, and Vitest for the language switcher.
  - **Verified:** CI passes on the latest versions, the minimum and the next PHP, with the end-to-end specs on the latest. Locally, the end-to-end specs also pass on WordPress 6.6 with WooCommerce 9.2, and the scale gate on a 1% data set.

- **CTL-30 The category index (CAT-3, CTL-17).**
  - `categories` mirrors WooCommerce's product categories: administrators keep managing them in WooCommerce (CTL-21), and Mercatus indexes them.
  - A new or renamed category is indexed at once. A moved one reindexes its subtree on the bulk lane, then rebuilds its products' facets in batches, coalesced per category. A deleted one's row goes; WordPress re-saves its products' categories, which rebuilds their facets. The reconciler's walk (CTL-12) repairs what the hooks missed.
  - With a multilingual plugin, the index holds the original language's tree. A translated category maps to its original, as a product does (CTL-25), and the row keeps each language's term, name and slug, so filters and counts are the same in every language and responses use the visitor's.
  - `GET /catalog/categories` reads the index instead of WordPress's term query, with the same response and cursors (CTL-27).
- **CTL-31 Two tiers (CAT-2).**
  - Tier 1 is 5a's: the WooCommerce attributes that make a variable product's variations (CTL-21).
  - Tier 2 is 5b's: the specifications buyers filter by, such as Material or Screen size, kept in Mercatus's tables and never registered as `pa_*` taxonomies (G-DB-2).
- **CTL-32 Facets are a projection (CAT-4, DRY-2).**
  - The shared runner rebuilds a product's `catalog_facets` rows together with its availability rows, from the same sources, so they share its purchasability, categories and location. Filters and counts read only purchasable rows, as lists do.
  - A product's rows hold its specification values (CTL-36), and its categories under the reserved attribute `0`: one row for each category on the path of each of its categories. A branch is then one indexed lookup, and `wp_term_relationships` is never joined (CAT-5, Phase 3's exit gate).
  - Facets hold all of a product's values; a category's schema decides which filters its pages show (CTL-33).
- **CTL-33 Schemas follow the category tree (CAT-3).**
  - A map on a category applies to its whole branch: a category's schema is the union of the maps on its path, and an attribute is required when any of them requires it.
  - `category_path` lets one indexed prefix query find the maps that apply.
  - A map change rebuilds no facet rows (CTL-32); it refreshes the branch's cached schemas.
  - A category's map is replaced as a whole (`PUT`), guarded by the category's `version` (PLAT-9).
- **CTL-34 Search reads only projections (CAT-5).**
  - Core's `CatalogSearchPort` filters through `catalog_facets` joined with `offer_availability`, pages with cursors, and never reads `wp_postmeta`, `wp_term_relationships` or WooCommerce's product queries.
  - Results come newest first, by price, or by relevance with a search.
- **CTL-35 Master v2.13.** These needed the master document changed before approval; master v2.13 made them (merged 2026-11-30):
  - **CAT-2:** `product_specifications` joins Tier 2's tables (CTL-36).
  - **CAT-3:** its paths gain the `/catalog` prefix that API-2 gives them, so they can't be confused with the attribute administration routes.
  - **CAT-5:** lists may also read the `catalog_search` and `catalog_facet_counts` projections (CTL-40, CTL-41).
  - **API-2:** the attribute administration endpoints (CTL-38).
  - **DATA-2:** `product_specifications`, `catalog_search` and `catalog_facet_counts`.
  - **PLAT-3:** the schema and terms reads join the public reads that send L3 headers.

- **CTL-36 Specification values (OQ-9).**
  - A product's Tier 2 values live in a new Mercatus table, `product_specifications`: one row per catalog product, attribute and value, with a number's value in `numeric_value`. Master v2.13 added it to CAT-2 and DATA-2.
  - One set serves every translation of a product (CTL-25). Changing it bumps the product's version (CTL-7), and rebuilds its facet rows and search text (CTL-32, CTL-40).
  - Values are checked against the schema of the product's categories when they're set (CTL-33). Values left from earlier categories stay until the vendor removes them: the form marks them, and the new categories' pages show no filter for them.
  - Merging or deleting a value changes its rows in one statement, then rebuilds the affected products on the bulk lane.
  - Administrators edit any product's values in a Specifications tab of WooCommerce's product editor, through the same command and checks. That's where the marketplace's own products get theirs, since administrators manage them in WooCommerce (CTL-23).
- **CTL-37 Attribute types (OQ-10).**
  - Select (one value), multi-select (several), number (an exact decimal in the attribute's unit, filtered by a range), and yes or no. A yes-or-no attribute has two fixed values, so it filters like a select.
  - Each type is one class behind a type contract (checking, storing, filtering and showing values), so Pro can add types (§7).
  - Free text isn't a type in 5b: it would be vendor text in every language, with no filter to justify it.
- **CTL-38 Who manages attributes (OQ-11).**
  - Administrators, and managers holding a new `attributes.manage` permission, manage Tier 2 attributes, their values and the category maps on the dashboard's Attributes screen, through the administration endpoints master v2.13 added to API-2.
  - **Vendors** choose values, and may add values to a select or multi-select from the product form, as they may to shared variation attributes (CTL-21):
    - plain text, matched against the attribute's values ignoring case before a new one is created;
    - created in the product's original language (CTL-45);
    - audited with the vendor who added it (`catalog.attribute_value.created`), and marked on the Attributes screen, where administrators and managers rename, merge or delete it.
  - Number and yes-or-no attributes take no new values.
- **CTL-39 Required attributes (OQ-12).**
  - Publishing needs every attribute that the schema of the product's categories requires, as it needs a regular price (CTL-22). `POST /me/products/{id}/publish` refuses with 422, naming the missing attributes. Drafts may be incomplete.
  - A change to a published product can't remove a required value.
  - A requirement added later unpublishes nothing: published products stay published, their vendors see what's missing, and they need it the next time they publish.
  - The marketplace's own products aren't checked; administrators see what's missing in the Specifications tab (CTL-36).
- **CTL-40 Text search (OQ-13).**
  - Each catalog product has one row per language in a new `catalog_search` table, holding its name, SKU, category names and specification values in that language. It's rebuilt with the product's other rows (CTL-32). Master v2.13 added it to DATA-2, and to the projections CAT-5's lists read.
  - A search uses the table's FULLTEXT index in natural-language mode, joined with the purchasable rows, and sorts by relevance. Results by relevance stop at the first 1,000 matches, as approximate counts do (CTL-41).
  - A search whose words are all shorter than the server's minimum (three letters by default) matches names by prefix instead.
  - Languages written without spaces, such as Chinese or Japanese, match only whole runs of text, since MariaDB has no ngram parser. Pro's external engines serve them better.
- **CTL-41 Facet counts (OQ-14, CAT-4).**
  - A new `catalog_facet_counts` table keeps, for each category and for the whole catalog, the number of purchasable products with each attribute value, and each number attribute's lowest and highest value. Master v2.13 added it to DATA-2, and to the projections CAT-5's lists read.
  - It's updated on the bulk lane as products' facets change, coalesced per category, so it may trail the catalog by a few seconds. A category's own page, with no search, other filters or store, reads its counts there without counting.
  - With a search, filters or a store, counts come from the first 1,000 matches, and the response marks them approximate.
  - Subcategories' counts are rows of the reserved category attribute (CTL-32).
- **CTL-42 Variation attributes as filters (OQ-15).**
  - Each shared variation attribute (a `pa_*` taxonomy, CTL-21) gets a linked multi-select in `attributes`, whose values mirror its terms, since facets reference Tier 2 values (DATA-2). They follow WooCommerce's attribute and term changes, including the values vendors add there (CTL-21).
  - A variable product's rows for it come from its purchasable variations, so Size M counts only while a variation in size M can be bought.
  - Linked attributes take their names and translations from WooCommerce's terms, which are edited there. On the Attributes screen they can only be mapped to category branches, never required.
  - A product's own variation attributes don't filter.
- **CTL-43 Searching near a place is Pro's (OQ-16).**
  - Core 5b adds no place search. Pro's Multi-Location adds it on the coordinates and `geo_cell` that locations and availability rows already hold (CAT-6), with `GeohashNeighbourCellsTest` and `GeoSearchHundredThousandOfferBenchmarkTest` (TEST-3 row 14).
  - This corrects 5a's scope, which listed it for 5b (§1).
- **CTL-44 The catalog page (OQ-17).**
  - A `mercatus/catalog` block on a Catalog page that Mercatus creates on the first wp-admin load after activation and records in `core.catalog.catalog_page`, as it does the store list page (STO-10). A translation of the page counts as the page, as the dashboard's does (VEN-15).
  - Rendered on the server from the projections (ARCH-9, CAT-5): a search box, the category tree by level, the filters of the browsed category's schema with their counts, results with "Sold by" (CTL-16), and the next page by cursor.
  - Every filter is a plain link carrying the filters in its query string, so the page works without JavaScript and can be cached. Filter links carry `rel="nofollow"`, so crawlers don't walk every combination.
  - Filtering without reloads, through WordPress's Interactivity API, can follow later.
- **CTL-45 Translated attributes and values (OQ-18).**
  - Mercatus keeps each Tier 2 attribute's and value's name in every language (`i18n`), edited on the Attributes screen with the language switcher the product form has (CTL-25), over the multilingual plugin's languages.
  - Values vendors add are created in the product's original language (CTL-38); translating them is the marketplace's job, as for shared terms (CTL-21).
  - Reads use the visitor's language, falling back to the original, and each language's search text uses its names (CTL-40). Linked variation attributes and categories follow the plugin's term translations (CTL-30, CTL-42).

## 11. Open questions
None. 5a's eight were answered on 2026-11-11 and are recorded as CTL-19 to CTL-26; 5b's ten (OQ-9 to OQ-18) were answered on 2026-11-30 and are recorded as CTL-36 to CTL-45.

## 12. Done when
- Master v2.12 is merged (CTL-18).
- The 5a half of TEST-3 row 6 passes with and without a persistent cache, with `UploadMimeSvgPolicyTest` and `WooCommerceProductRestAccessTest`.
- `openapi/mercatus-v1.yaml` includes this module's routes, and Redocly passes.
- The scale gate has the catalog scenarios, with their ceilings fixed.
- The end-to-end specs pass in CI, on the latest versions and on WordPress 6.6 with WooCommerce 9.2.
- No Section 2 guardrail is violated, and this file is marked Implemented for 5a. Phase 3's exit gate waits for 5b.
- **5b (discovery):**
  - Master v2.13 is merged (CTL-35).
  - The 5b half of TEST-3 row 6 passes with and without a persistent cache, with `HundredThousandProductFacetBenchmarkTest` within PLAT-10's ceilings on the full data set.
  - `openapi/mercatus-v1.yaml` includes 5b's routes, and Redocly passes.
  - The end-to-end specs pass in CI, and on WordPress 6.6 with WooCommerce 9.2.
  - No Section 2 guardrail is violated, and this file is marked Implemented for 5b, which completes Phase 3's exit gate (TEST-3 row 6 with the 100,000-product facet ceilings).
