-- Purchase dashboard: all catalogue products without a default supplier.
-- Safe to run more than once.

INSERT INTO `dashboard` (
    `tab`, `store`, `panel`, `name`, `function`, `description`,
    `counter`, `created_at`, `updated_at`
)
SELECT
    'purchase',
    'ASM',
    'products_without_default_supplier',
    'PRODUCTS WITHOUT DEFAULT SUPPLIER',
    'dashboard::productsWithoutDefaultSupplier',
    'All products whose default supplier is not defined (id_supplier is 0 or NULL).',
    0,
    NOW(),
    NOW()
WHERE NOT EXISTS (
    SELECT 1
    FROM `dashboard`
    WHERE `tab` = 'purchase'
      AND `store` = 'ASM'
      AND `panel` = 'products_without_default_supplier'
);
