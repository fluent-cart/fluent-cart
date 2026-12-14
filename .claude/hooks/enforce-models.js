#!/usr/bin/env node

/**
 * Claude Code PreToolUse Hook: Enforce FluentCart Models & CLI Commands
 *
 * Handles: Edit, Write (PHP files) and Bash (DB commands)
 *
 * Blocks raw SQL/DB queries that target FluentCart's own fct_* tables,
 * since those all have Eloquent-style Models. Allows raw queries against
 * WordPress core tables (wp_options, wp_posts, wp_users, etc.).
 */

const TABLE_TO_MODEL = {
  fct_activity: 'Activity',
  fct_applied_coupons: 'AppliedCoupon',
  fct_atts_groups: 'AttributeGroup',
  fct_atts_relations: 'AttributeRelation',
  fct_atts_terms: 'AttributeTerm',
  fct_carts: 'Cart',
  fct_coupons: 'Coupon',
  fct_customer_addresses: 'CustomerAddresses',
  fct_customer_meta: 'CustomerMeta',
  fct_customers: 'Customer',
  fct_label: 'Label',
  fct_label_relationships: 'LabelRelationship',
  fct_meta: 'Meta',
  fct_order_addresses: 'OrderAddress',
  fct_order_download_permissions: 'OrderDownloadPermission',
  fct_order_items: 'OrderItem',
  fct_order_meta: 'OrderMeta',
  fct_order_operations: 'OrderOperation',
  fct_order_tax_rate: 'OrderTaxRate',
  fct_order_transactions: 'OrderTransaction',
  fct_orders: 'Order',
  fct_product_details: 'ProductDetail',
  fct_product_downloads: 'ProductDownload',
  fct_product_meta: 'ProductMeta',
  fct_product_variations: 'ProductVariation',
  fct_scheduled_actions: 'ScheduledAction',
  fct_shipping_classes: 'ShippingClass',
  fct_shipping_methods: 'ShippingMethod',
  fct_shipping_zones: 'ShippingZone',
  fct_subscription_meta: 'SubscriptionMeta',
  fct_subscriptions: 'Subscription',
  fct_tax_classes: 'TaxClass',
  fct_tax_rates: 'TaxRate',
};

// CLI commands available in app/Hooks/CLI/Commands.php (utility/bulk ops only)
const CLI_COMMANDS = [
  'wp fluent_cart seed              — Seed dummy data',
  'wp fluent_cart seed_all           — Seed all data types',
  'wp fluent_cart migrate_fresh      — Fresh migration + seed',
  'wp fluent_cart recount_stats      — Recount order/customer/subscription stats',
  'wp fluent_cart clone_orders       — Clone existing orders',
  'wp fluent_cart anonymize_customers — Anonymize customer data',
  'wp fluent_cart sync_product_names — Sync product names',
  'wp fluent_cart test_email         — Send test email notifications',
  'wp fluent_cart migrate_customers  — Migrate customers from WooCommerce',
  'wp fluent_cart migrate_orders     — Migrate orders from WooCommerce',
];

// Files that legitimately need raw queries
const ALLOWED_PATHS = [
  '/database/',
  '/CLI/',
  '/Seeder/',
  '/vendor/',
  '/Migrations/',
  '/BatchQuery/',
  '/Connection/',
  '/Query/',
  '/tests/',
];

function run() {
  let input = '';

  process.stdin.setEncoding('utf8');
  process.stdin.on('data', (chunk) => { input += chunk; });
  process.stdin.on('end', () => {
    try {
      const data = JSON.parse(input);
      const toolName = data.tool_name || '';
      const toolInput = data.tool_input || {};

      if (toolName === 'Edit' || toolName === 'Write') {
        checkFileContent(toolName, toolInput);
      } else if (toolName === 'Bash') {
        checkBashCommand(toolInput);
      } else {
        process.exit(0);
      }
    } catch (e) {
      process.exit(0);
    }
  });
}

/**
 * Check Edit/Write tool calls for raw queries against fct_* tables
 */
function checkFileContent(toolName, toolInput) {
  const content = toolName === 'Edit' ? (toolInput.new_string || '') : (toolInput.content || '');
  const filePath = toolInput.file_path || '';

  // Only check PHP files
  if (!filePath.endsWith('.php')) {
    process.exit(0);
  }

  // Allow files that legitimately need raw queries
  if (ALLOWED_PATHS.some((p) => filePath.includes(p))) {
    process.exit(0);
  }

  const violations = [];

  // Pattern 1: $wpdb-> with fct_ table references
  if (/\$wpdb->/.test(content)) {
    const fctTables = findFctTableReferences(content);
    if (fctTables.length > 0) {
      violations.push({
        pattern: '$wpdb-> targeting FluentCart tables',
        tables: fctTables,
      });
    }
  }

  // Pattern 2: DB:: facade with fct_ references
  if (/DB::(table|raw|select|insert|update|delete|statement)\s*\(/.test(content)) {
    const fctTables = findFctTableReferences(content);
    if (fctTables.length > 0) {
      violations.push({
        pattern: 'DB:: facade targeting FluentCart tables',
        tables: fctTables,
      });
    }
  }

  // Pattern 3: Raw SQL strings referencing fct_ tables
  const sqlPatterns = /(SELECT|INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE)\s+.*(fct_\w+)/gi;
  let match;
  while ((match = sqlPatterns.exec(content)) !== null) {
    const tableName = match[2].toLowerCase();
    if (TABLE_TO_MODEL[tableName]) {
      violations.push({
        pattern: `Raw SQL "${match[1]}" on FluentCart table`,
        tables: [tableName],
      });
    }
  }

  if (violations.length === 0) {
    process.exit(0);
  }

  // Build block message
  const allTables = [...new Set(violations.flatMap((v) => v.tables))];
  const modelSuggestions = allTables
    .map((t) => `  ${t} → ${TABLE_TO_MODEL[t]} (app/Models/${TABLE_TO_MODEL[t]}.php)`)
    .join('\n');
  const violationLines = violations.map((v) => `  - ${v.pattern}: ${v.tables.join(', ')}`).join('\n');

  block([
    'BLOCKED: Raw query against FluentCart tables that have Models.',
    '',
    'Violations:',
    violationLines,
    '',
    'Use these Models instead:',
    modelSuggestions,
    '',
    'Also check:',
    '  - app/Services/ — Business logic services',
    '  - api/Resource/ — Resource API layer with static CRUD methods',
    '  - app/Hooks/CLI/Commands.php — CLI commands for bulk/utility ops (see below)',
    '',
    'Use Model::where(), ->with(), ->find(), CanSearch trait.',
    'Raw queries against wp_options, wp_posts, wp_users etc. are fine — WP core tables have no Models.',
  ]);
}

/**
 * Check Bash tool calls for DB commands targeting fct_* tables
 */
function checkBashCommand(toolInput) {
  const command = toolInput.command || '';
  const trimmed = command.trimStart();

  // Only check commands that start with a DB tool
  if (!/^(wp\s+db\s+query|mysql\s|mysqldump\s)/i.test(trimmed)) {
    process.exit(0);
  }

  const found = findFctTableReferences(command);
  if (found.length === 0) {
    process.exit(0);
  }

  const modelSuggestions = found
    .map((t) => `  ${t} → ${TABLE_TO_MODEL[t]} (app/Models/${TABLE_TO_MODEL[t]}.php)`)
    .join('\n');

  block([
    'BLOCKED: Raw SQL command targeting FluentCart tables.',
    '',
    `Tables detected: ${found.join(', ')}`,
    '',
    'Use Models instead:',
    modelSuggestions,
    '',
    'Available CLI commands (app/Hooks/CLI/Commands.php) for bulk/utility ops:',
    ...CLI_COMMANDS.map((c) => `  ${c}`),
    '',
    'Note: CLI commands cover bulk/utility operations only.',
    'For specific CRUD, use the Models via wp tinker or a PHP snippet.',
    'Raw queries against wp_options, wp_posts, wp_users etc. are fine.',
  ]);
}

/**
 * Find references to fct_* table names in content
 */
function findFctTableReferences(content) {
  const found = [];
  const matches = content.match(/fct_[a-z_]+/gi) || [];

  for (const m of matches) {
    const table = m.toLowerCase();
    if (TABLE_TO_MODEL[table] && !found.includes(table)) {
      found.push(table);
    }
  }

  return found;
}

/**
 * Output block message to stderr and exit with code 2
 */
function block(lines) {
  process.stderr.write(lines.join('\n') + '\n');
  process.exit(2);
}

run();