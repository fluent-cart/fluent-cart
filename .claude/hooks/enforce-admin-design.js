#!/usr/bin/env node

/**
 * Claude Code PreToolUse Hook: Enforce Admin Design Tokens
 *
 * Handles: Edit, Write on SCSS and Vue files under resources/styles/tailwind/
 * and resources/admin/
 *
 * Reads color tokens from resources/styles/tailwind/extends/color.js at runtime,
 * so it stays in sync when tokens change.
 *
 * Checks for:
 * 1. Arbitrary hex colors not in the token system
 * 2. !important usage in SCSS
 * 3. Missing dark: variants on bg-white in Vue files
 * 4. Raw CSS properties that should use Tailwind tokens (spacing, opacity, etc.)
 */

const fs = require('fs');
const path = require('path');

const COLOR_FILE = path.resolve(__dirname, '../../resources/styles/tailwind/extends/color.js');

// Common CSS hex values that are always allowed
const ALWAYS_ALLOWED = new Set([
  '#fff', '#ffffff', '#000', '#000000', '#333',
]);

// Paths to skip checking
const SKIP_PATHS = [
  '/node_modules/', '/vendor/', '/dist/', '/assets/',
  '/dev/admin-design/', 'tailwind.config', 'vite.config', '/extends/',
];

// Raw CSS properties that should use Tailwind @apply or utility classes instead
const RAW_CSS_PATTERNS = [
  { pattern: /\b(?:padding|margin)\s*:\s*\d+px/g, message: 'Use Tailwind spacing tokens (p-*, m-*) or @apply instead of raw padding/margin px values' },
  { pattern: /\bgap\s*:\s*\d+px/g, message: 'Use Tailwind gap tokens (gap-*) or @apply instead of raw gap px values' },
  { pattern: /\bopacity\s*:\s*[\d.]+/g, message: 'Use Tailwind opacity tokens (opacity-*) or @apply instead of raw opacity values' },
  { pattern: /\bfont-size\s*:\s*\d+px/g, message: 'Use Tailwind fontSize tokens (text-*) or @apply instead of raw font-size px values' },
  { pattern: /\bborder-radius\s*:\s*\d+px/g, message: 'Use Tailwind borderRadius tokens (rounded-*) or @apply instead of raw border-radius px values' },
  { pattern: /\bwidth\s*:\s*\d+px/g, message: 'Use Tailwind width tokens (w-*) or @apply instead of raw width px values' },
  { pattern: /\bheight\s*:\s*\d+px/g, message: 'Use Tailwind height tokens (h-*) or @apply instead of raw height px values' },
];

/**
 * Extract all hex color values from color.js
 */
function loadTokenHexes() {
  const hexes = new Set();

  try {
    const content = fs.readFileSync(COLOR_FILE, 'utf8');
    const matches = content.match(/#[0-9a-fA-F]{3,8}/g) || [];
    for (const hex of matches) {
      hexes.add(hex.toLowerCase());
      // Also add 3-char shorthand if applicable
      if (hex.length === 7) {
        const r = hex[1], g = hex[3], b = hex[5];
        if (hex[1] === hex[2] && hex[3] === hex[4] && hex[5] === hex[6]) {
          hexes.add(`#${r}${g}${b}`.toLowerCase());
        }
      }
    }
  } catch (e) {
    // If we can't read the file, don't block anything
    return null;
  }

  return hexes;
}

function run() {
  let input = '';

  process.stdin.setEncoding('utf8');
  process.stdin.on('data', (chunk) => { input += chunk; });
  process.stdin.on('end', () => {
    try {
      const data = JSON.parse(input);
      const toolName = data.tool_name || '';
      const toolInput = data.tool_input || {};

      if (toolName !== 'Edit' && toolName !== 'Write') {
        process.exit(0);
      }

      checkDesignTokens(toolName, toolInput);
    } catch (e) {
      process.exit(0);
    }
  });
}

function checkDesignTokens(toolName, toolInput) {
  const content = toolName === 'Edit' ? (toolInput.new_string || '') : (toolInput.content || '');
  const filePath = toolInput.file_path || '';

  // Only check SCSS and Vue files
  const isScss = filePath.endsWith('.scss') || filePath.endsWith('.css');
  const isVue = filePath.endsWith('.vue');

  if (!isScss && !isVue) {
    process.exit(0);
  }

  // Must be in relevant directories
  if (!filePath.includes('/styles/tailwind/') && !filePath.includes('/resources/admin/')) {
    process.exit(0);
  }

  // Skip allowed paths
  if (SKIP_PATHS.some((p) => filePath.includes(p))) {
    process.exit(0);
  }

  const warnings = [];

  // Check 1: Arbitrary hex colors
  const tokenHexes = loadTokenHexes();
  if (tokenHexes) {
    const hexMatches = content.match(/#[0-9a-fA-F]{3,8}\b/g) || [];
    const arbitraryHexes = [];

    for (const hex of hexMatches) {
      const normalized = hex.toLowerCase();
      if (ALWAYS_ALLOWED.has(normalized)) continue;
      const hexPos = content.indexOf(hex);
      // Skip HTML entities like &#127466; (preceded by &)
      if (hexPos > 0 && content[hexPos - 1] === '&') continue;
      // Skip hex inside SVG data URIs
      if (content.includes('data:image/svg') && hexPos > content.indexOf('data:image/svg')) continue;
      // Skip hex inside url() — encoded SVG backgrounds
      const before200 = content.substring(Math.max(0, hexPos - 200), hexPos);
      if (before200.includes('url(') && !before200.includes(')')) continue;
      // Skip hex inside inline SVG markup
      const before500 = content.substring(Math.max(0, hexPos - 500), hexPos);
      if (before500.includes('<svg') && !before500.includes('</svg>')) continue;

      if (!tokenHexes.has(normalized)) {
        if (!arbitraryHexes.includes(normalized)) {
          arbitraryHexes.push(normalized);
        }
      }
    }

    if (arbitraryHexes.length > 0) {
      warnings.push(`Arbitrary hex colors: ${arbitraryHexes.join(', ')}. Use tokens from extends/color.js. See dev/admin-design/DESIGN_SYSTEM.md`);
    }
  }

  // Check 2: !important in SCSS (allow #{!important} which is the Tailwind @apply workaround)
  if (isScss && content.includes('!important') && !content.includes('#{!important}')) {
    const lines = content.split('\n');
    const hasRealImportant = lines.some((line) => {
      const trimmed = line.trim();
      return trimmed.includes('!important') && !trimmed.includes('#{!important}');
    });
    if (hasRealImportant) {
      warnings.push('Avoid !important — #fct_admin_app_wrapper handles specificity. Use a more specific selector instead.');
    }
  }

  // Check 3: Missing dark: variant for bg-white in Vue templates
  if (isVue) {
    const bgWhiteCount = (content.match(/\bbg-white\b/g) || []).length;
    const darkBgCount = (content.match(/\bdark:bg-/g) || []).length;
    if (bgWhiteCount > 0 && darkBgCount === 0) {
      warnings.push('bg-white without dark: variant. Add dark:bg-dark-700 (cards) or dark:bg-dark-800 (page bg).');
    }
  }

  // Check 4: Raw CSS properties in <style> blocks that should use Tailwind tokens
  if (isVue || isScss) {
    // Extract <style> content from Vue files, or use full content for SCSS
    let styleContent = content;
    if (isVue) {
      const styleMatch = content.match(/<style[^>]*>([\s\S]*?)<\/style>/g);
      styleContent = styleMatch ? styleMatch.join('\n') : '';
    }

    if (styleContent) {
      const rawCssWarnings = [];
      for (const { pattern, message } of RAW_CSS_PATTERNS) {
        // Reset regex lastIndex
        pattern.lastIndex = 0;
        const matches = styleContent.match(pattern);
        if (matches && matches.length > 0) {
          rawCssWarnings.push(`${message} (found: ${matches.slice(0, 3).join(', ')}${matches.length > 3 ? '...' : ''})`);
        }
      }
      if (rawCssWarnings.length > 0) {
        warnings.push('Raw CSS values detected in <style> block. Use Tailwind @apply with design tokens instead:\n    ' + rawCssWarnings.join('\n    '));
      }
    }
  }

  if (warnings.length === 0) {
    process.exit(0);
  }

  // Blocking violations: hex colors and !important must never slip through
  const blockingWarnings = warnings.filter(w =>
    w.startsWith('Arbitrary hex colors') || w.startsWith('Avoid !important')
  );
  // Advisory warnings: raw CSS px values are sometimes unavoidable (e.g. grid columns, flag heights)
  const advisoryWarnings = warnings.filter(w => !blockingWarnings.includes(w));

  if (advisoryWarnings.length > 0) {
    process.stderr.write([
      'ADMIN DESIGN ADVISORY — prefer @apply with Tailwind tokens over raw CSS values:',
      '',
      ...advisoryWarnings.map((w, i) => `  ${i + 1}. ${w}`),
      '',
      'Only keep raw px values when no token equivalent exists (e.g. grid-template-columns, flag dimensions).',
      '',
    ].join('\n') + '\n');
  }

  if (blockingWarnings.length > 0) {
    process.stderr.write([
      'ADMIN DESIGN BLOCKED — fix these violations before writing to this file:',
      '',
      ...blockingWarnings.map((w, i) => `  ${i + 1}. ${w}`),
      '',
      'Rules: use tokens from extends/color.js, no !important, @apply in global SCSS not Vue scoped styles.',
      'See dev/admin-design/DESIGN_SYSTEM.md',
      '',
    ].join('\n') + '\n');
    process.exit(2);
  }

  process.exit(0);
}

run();