// [name, attrs, children]
const INK = '#14130f', IVORY = '#f7f4ef', MUTED = '#6b665e', LINE = '#e4ded4', BRASS = '#9a7b4f', DARK = '#1a1916', SAND = '#efe9df';
const IMG = 'https://fcimage.sirv.com/products/velmora-watch/';
const pad = (t, b, x = '24px') => ({top: t, bottom: b, left: x, right: x});
const P = (content, typo = {}, color = MUTED, extra = {}) => ['core/paragraph', {content, style: {typography: typo, color: {text: color}, ...extra}}];
const eyebrow = (text, color = BRASS, align) => P(text, {fontSize: '12px', fontWeight: '500', letterSpacing: '0.24em', textTransform: 'uppercase', ...(align ? {textAlign: align} : {})}, color);
const H = (level, content, typo, color = INK, extra = {}) => ['core/heading', {level, content, style: {typography: typo, color: {text: color}, ...extra}}];
const line = (color = LINE) => ['core/separator', {className: 'is-style-wide', style: {color: {background: color}}}];
const spacer = (h) => ['core/spacer', {height: h}];
const section = (bg, padding, size, children, text) => ['core/group', {tagName: 'section', align: 'full', style: {spacing: {padding}, color: {background: bg, ...(text ? {text} : {})}}, layout: {type: 'constrained', contentSize: size}}, children];
const details = (summary, body) => ['core/details', {summary, style: {typography: {fontSize: '15px'}, spacing: {padding: {top: '18px', bottom: '18px'}}}}, [P(body, {fontSize: '15px', lineHeight: '1.7'})]];
const spec = (label, value) => ['core/columns', {isStackedOnMobile: false, style: {spacing: {margin: {top: '0', bottom: '0'}, padding: {top: '20px', bottom: '20px'}}, border: {bottom: {color: LINE, width: '1px', style: 'solid'}}}}, [
  ['core/column', {width: '40%'}, [P(label, {fontSize: '12px', fontWeight: '500', letterSpacing: '0.18em', textTransform: 'uppercase'})]],
  ['core/column', {width: '60%'}, [P(value, {fontSize: '16px', lineHeight: '1.6'}, INK)]],
]];
const trust = (title, body) => ['core/column', {}, [
  H(3, title, {fontSize: '15px', fontWeight: '500', letterSpacing: '0.02em'}, INK, {spacing: {margin: {bottom: '8px'}}}),
  P(body, {fontSize: '14px', lineHeight: '1.6'}),
]];
const band = (img, alt, name, price, body) => ['core/column', {}, [
  ['core/image', {url: IMG + img, alt, aspectRatio: '4/5', scale: 'cover', style: {color: {}}}],
  eyebrow(price, BRASS),
  H(3, name, {fontSize: '26px', fontWeight: '300', letterSpacing: '-0.01em'}, INK, {spacing: {margin: {top: '4px', bottom: '8px'}}}),
  P(body, {fontSize: '15px', lineHeight: '1.7'}),
]];

module.exports = [
  // 1. Hero: gallery + buy box
  section(IVORY, pad('40px', '112px'), '1240px', [
    // Product Gallery must be a direct child of Product Info, so the columns go inside the gallery.
    ['fluent-cart/product-info', {product_id: 2689, query_type: 'custom'}, [
      ['fluent-cart/product-gallery', {inside_product_info: 'yes'}, [
      ['core/columns', {style: {spacing: {blockGap: {left: '80px'}}}}, [
        ['core/column', {width: '58%'}, [
            ['fluent-cart/gallery-content', {enableImageZoom: 'yes', border_radius: '0px', bg_color: SAND}],
            ['fluent-cart/gallery-controls', {orientation: 'horizontal', thumbnailMode: 'by-variants', thumb_size: '84px', gap: '12px', border_radius: '0px', border_color: LINE, active_border_color: INK, style: {spacing: {margin: {top: '16px'}}}}],
        ]],
        ['core/column', {width: '42%'}, [
          eyebrow('The Velmora Collection'),
          ['fluent-cart/product-title', {style: {typography: {fontSize: '52px', fontWeight: '300', letterSpacing: '-0.02em', lineHeight: '1.05'}, color: {text: INK}, spacing: {margin: {top: '12px', bottom: '12px'}}}}],
          ['fluent-cart/product-rating', {}],
          ['fluent-cart/excerpt', {style: {typography: {fontSize: '17px', lineHeight: '1.7'}, color: {text: MUTED}}}],
          spacer('8px'),
          line(),
          ['fluent-cart/buy-section', {inside_product_info: 'yes'}, [
            ['fluent-cart/variation-price', {compare_color: MUTED, style: {typography: {fontSize: '26px', fontWeight: '400', letterSpacing: '-0.01em'}, color: {text: INK}, spacing: {margin: {top: '24px', bottom: '24px'}}}}],
            ['fluent-cart/variations', {label_color: MUTED, label_font_size: '12px', button_color: INK, button_bg_color: '#ffffff', button_border_color: LINE, selected_color: IVORY, selected_bg_color: INK, selected_border_color: INK, tab_color: MUTED, tab_active_color: INK}],
            ['fluent-cart/quantity', {label_color: MUTED, border_radius: '0px', style: {spacing: {margin: {top: '24px', bottom: '24px'}}}}],
            ['fluent-cart/buy-now-button', {text: 'Buy it now', enable_modal_checkout: true, style: {color: {background: INK, text: IVORY}, border: {radius: '0px', width: '1px', color: INK, style: 'solid'}, spacing: {padding: {top: '18px', bottom: '18px', left: '32px', right: '32px'}}, typography: {fontSize: '14px'}}}],
            ['fluent-cart/add-to-cart-button', {style: {color: {background: 'transparent', text: INK}, border: {radius: '0px', width: '1px', color: INK, style: 'solid'}, spacing: {padding: {top: '18px', bottom: '18px', left: '32px', right: '32px'}, margin: {top: '12px'}}, typography: {fontSize: '14px'}}}],
          ]],
          ['fluent-cart/stock', {style: {typography: {fontSize: '13px'}, spacing: {margin: {top: '16px'}}}}],
          spacer('24px'),
          line(),
          details('Delivery &amp; returns', 'Every Velmora ships insured in its presentation box. Package 12 × 6 × 6 in, 0.3 kg. Unworn pieces can be returned within 30 days.'),
          line(),
          details('Choosing a band', 'Leather softens and takes on character with wear. Nylon is the lightest and dries quickly. Metal is the most formal, and the most durable.'),
          line(),
          details('In the box', 'Your watch, presented in the Velmora special box, ready to give or to keep.'),
          line(),
        ]],
      ]],
      ]],
    ]],
  ]),
  // 2. Trust row
  section('#ffffff', pad('48px', '48px'), '1240px', [
    ['core/columns', {style: {spacing: {blockGap: {left: '48px'}}}}, [
      trust('Insured delivery', 'Shipped in its presentation box, tracked to your door.'),
      trust('Nine ways to wear it', 'Three bands, three colourways. One watch, made to suit you.'),
      trust('30-day returns', 'Not the one? Send it back unworn within 30 days.'),
      trust('Secure checkout', 'Encrypted payment, with one-time or flexible pricing.'),
    ]],
  ]),
  // 3. Story (dark)
  section(DARK, pad('144px', '144px'), '760px', [
    eyebrow('Craft', BRASS, 'center'),
    H(2, 'Made to be worn, not kept in a drawer.', {fontSize: '48px', fontWeight: '300', letterSpacing: '-0.02em', lineHeight: '1.15', textAlign: 'center'}, SAND, {spacing: {margin: {top: '20px', bottom: '28px'}}}),
    P('A quiet dial, a case sized for every wrist, and a band you choose for the life you lead. The Velmora is designed around restraint: nothing added that you would not notice missing.', {fontSize: '19px', lineHeight: '1.8', textAlign: 'center'}, '#a39d92'),
  ], SAND),
  // 4. Three bands
  section(IVORY, pad('128px', '128px'), '1240px', [
    ['core/columns', {verticalAlignment: 'bottom', style: {spacing: {margin: {bottom: '56px'}}}}, [
      ['core/column', {verticalAlignment: 'bottom', width: '60%'}, [
        eyebrow('Three bands'),
        H(2, 'One watch. Three characters.', {fontSize: '44px', fontWeight: '300', letterSpacing: '-0.02em', lineHeight: '1.1'}, INK, {spacing: {margin: {top: '16px'}}}),
      ]],
      ['core/column', {verticalAlignment: 'bottom', width: '40%'}, [
        P('Each band comes in Dark Navy, Dark Green and Gold. Choose yours above.', {fontSize: '16px', lineHeight: '1.7'}),
      ]],
    ]],
    ['core/columns', {style: {spacing: {blockGap: {left: '32px'}}}}, [
      band('leather/dark-navy.png', 'Velmora watch with a dark navy leather band', 'Leather', 'From $44.99', 'Supple, warm and personal. It softens to your wrist over the first weeks of wear.'),
      band('nylon/dark-green.png', 'Velmora watch with a dark green nylon band', 'Nylon', 'From $69.99', 'Light and easy. Made for travel, weekends and long days outdoors.'),
      band('metal/gold.png', 'Velmora watch with a gold metal band', 'Metal', 'From $99.99', 'Polished and assured. The most formal Velmora, and the one that lasts the longest.'),
    ]],
  ]),
  // 5. Specifications
  section('#ffffff', pad('128px', '128px'), '1240px', [
    ['core/columns', {style: {spacing: {blockGap: {left: '80px'}}}}, [
      ['core/column', {width: '35%'}, [
        eyebrow('Details'),
        H(2, 'Specifications', {fontSize: '40px', fontWeight: '300', letterSpacing: '-0.02em'}, INK, {spacing: {margin: {top: '16px', bottom: '16px'}}}),
        P('Everything you need to know before it reaches your wrist.', {fontSize: '16px', lineHeight: '1.7'}),
      ]],
      ['core/column', {width: '65%'}, [
        spec('Band', 'Leather, nylon or metal'),
        spec('Colourways', 'Dark Navy, Dark Green, Gold'),
        spec('Presentation', 'Velmora special box'),
        spec('Package size', '12 × 6 × 6 in'),
        spec('Shipping weight', '0.3 kg'),
      ]],
    ]],
  ]),
  // 6. Reviews
  section(IVORY, pad('128px', '96px'), '1040px', [
    eyebrow('Reviews', BRASS, 'center'),
    H(2, 'What wearers say', {fontSize: '40px', fontWeight: '300', letterSpacing: '-0.02em', textAlign: 'center'}, INK, {spacing: {margin: {top: '16px', bottom: '48px'}}}),
    ['fluent-cart/product-reviews', {query_type: 'custom', product_id: 2689}],
  ]),
  // 7. Related
  section(IVORY, pad('32px', '128px'), '1240px', [
    line(),
    spacer('48px'),
    ['core/shortcode', {text: '[fluent_cart_related_products id="2689"]'}],
  ]),
];
