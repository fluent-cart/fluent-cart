<?php

namespace FluentCart\App\Hooks\Handlers\BlockEditors\Tabs\InnerBlocks;

use FluentCart\Framework\Support\Arr;

class InnerBlocks
{
    // Attributes that point to an element by its id.
    const ID_REFERENCES = [
        'for', 'aria-labelledby', 'aria-describedby', 'aria-controls', 'aria-owns', 'aria-details',
        'aria-errormessage', 'aria-activedescendant', 'list', 'form', 'headers',
    ];

    public static function register(): void
    {
        $self = new self();

        foreach ($self->getInnerBlocks() as $slug => $block) {
            register_block_type($slug, [
                'api_version'     => 3,
                'category'        => 'fluent-cart',
                'title'           => $block['title'],
                'parent'          => $block['parent'],
                'attributes'      => $block['attributes'] ?? [],
                'supports'        => $block['supports'],
                'render_callback' => $block['callback'],
            ]);
        }

        // Last, so the kept HTML is what WordPress printed after every other filter on a tab or its header.
        self::$printed = new \SplObjectStorage();
        self::$titles = new \SplObjectStorage();
        add_filter('render_block_fluent-cart/tab', [self::class, 'keepPrinted'], PHP_INT_MAX, 3);
        add_filter('render_block_fluent-cart/tab-header', [self::class, 'keepPrinted'], PHP_INT_MAX, 3);
        add_filter('pre_render_block', [self::class, 'keepPrintedLast'], 10, 2);
    }

    private function getInnerBlocks(): array
    {
        // Header and content come from the Tab's locked template, so they stay out of the inserter.
        $locked = ['html' => false, 'reusable' => false, 'inserter' => false];

        return [
            'fluent-cart/tab'         => [
                'title'    => __('Tab', 'fluent-cart'),
                'parent'   => ['fluent-cart/tabs'],
                // anchor: the HTML anchor field gives a tab an id, so a link to #that-id opens it.
                // Declared, so WordPress before 7.0 keeps it in the block comment: a tab saves no wrapper to read it from.
                'attributes' => ['anchor' => ['type' => 'string']],
                'supports' => ['html' => false, 'reusable' => false, 'anchor' => true],
                'callback' => [$this, 'renderTab'],
            ],
            'fluent-cart/tab-header'  => [
                'title'    => __('Tab Header', 'fluent-cart'),
                'parent'   => ['fluent-cart/tab'],
                'supports' => $locked,
                'callback' => [$this, 'renderHeader'],
            ],
            'fluent-cart/tab-content' => [
                'title'    => __('Tab Content', 'fluent-cart'),
                'parent'   => ['fluent-cart/tab'],
                'supports' => $locked,
                'callback' => [$this, 'renderContent'],
            ],
        ];
    }

    public function renderTab($attributes, $content, $block): string
    {
        // Visitors could never open a tab without a title, so it is not printed.
        if (!$block instanceof \WP_Block || !self::isPrintable($block)) {
            return '';
        }

        $html = $this->wrap('fct-tab', $content);

        // WordPress 7.0+ prints the anchor on dynamic blocks itself; older versions need it added here.
        // Checked on the output, so it is never added twice.
        $anchor = is_string($attributes['anchor'] ?? null) ? $attributes['anchor'] : '';
        if ($anchor !== '') {
            $tags = new \WP_HTML_Tag_Processor($html);
            if ($tags->next_tag() && $tags->get_attribute('id') === null) {
                $tags->set_attribute('id', $anchor);
                $html = $tags->get_updated_html();
            }
        }

        return $html;
    }

    // Each tab's and header's printed HTML, so neither is rendered again: the Tabs block passes its tabs to
    // fluent_cart/tabs/items, and the printable check reads the header.
    private static $printed = null;

    // Each header's title blocks as renderHeader() rendered them, for the title row.
    private static $titles = null;

    // Filters at the same priority run in the order they were added, so before a Tabs block renders its tabs,
    // keepPrinted moves behind every filter added so far (a plugin may add one at PHP_INT_MAX after FluentCart).
    public static function keepPrintedLast($pre, $parsedBlock)
    {
        if (is_array($parsedBlock) && ($parsedBlock['blockName'] ?? '') === 'fluent-cart/tabs') {
            foreach (['render_block_fluent-cart/tab', 'render_block_fluent-cart/tab-header'] as $hook) {
                remove_filter($hook, [self::class, 'keepPrinted'], PHP_INT_MAX);
                add_filter($hook, [self::class, 'keepPrinted'], PHP_INT_MAX, 3);
            }
        }

        return $pre;
    }

    public static function keepPrinted($html, $parsedBlock, $block = null)
    {
        if (self::$printed && $block instanceof \WP_Block) {
            self::$printed[$block] = (string) $html;
        }

        return $html;
    }

    public static function printedTab(\WP_Block $tab): string
    {
        return self::take(self::$printed, $tab);
    }

    // Read once and let go, so a request that renders many posts does not keep every tab in memory.
    private static function take($kept, \WP_Block $block): string
    {
        if (!$kept || !$kept->contains($block)) {
            return '';
        }

        $html = $kept[$block];
        $kept->detach($block);

        return $html;
    }

    // A tab added through fluent_cart/tabs/items, with the same rules and classes as a saved tab.
    public static function newTab(string $title, string $content, string $id = ''): array
    {
        if (!self::hasTitle($title)) {
            return [];
        }

        return [
            'id'    => $id,
            'title' => self::rowIds($title),
            'html'  => '<div' . ($id === '' ? '' : ' id="' . esc_attr($id) . '"') . ' class="fct-tab wp-block-fluent-cart-tab">'
                . '<div class="fct-tab__header wp-block-fluent-cart-tab-header">' . $title . '</div>'
                . '<div class="fct-tab__content wp-block-fluent-cart-tab-content">' . $content . '</div></div>',
        ];
    }

    // A tab's HTML without the id on its wrapper, for a tab whose id is already on the page.
    public static function withoutId(string $html): string
    {
        $tags = new \WP_HTML_Tag_Processor($html);
        if ($tags->next_tag(['class_name' => 'fct-tab'])) {
            $tags->remove_attribute('id');
        }

        return $tags->get_updated_html();
    }

    public function renderHeader($attributes, $content, $block): string
    {
        $title = (string) $content;
        // The title row reuses it, so a title renders once and both copies show the same output.
        if (self::$titles && $block instanceof \WP_Block) {
            self::$titles[$block] = $title;
        }

        return $this->wrap('fct-tab__header', $title);
    }

    /**
     * The tab's title as HTML for the Tabs block's title row, or '' when the tab is not printed.
     * The title blocks as the tab's own header rendered them, so the row matches it.
     *
     * @param \WP_Block $tab fluent-cart/tab block
     * @return string
     */
    public static function titleHtml(\WP_Block $tab): string
    {
        $header = self::header($tab);
        $title = $header ? self::take(self::$titles, $header) : '';

        // A tab hidden with the block "Hide" option prints nothing, so it gets no title in the row either.
        if (self::isHidden($tab->parsed_block) || !self::isPrintable($tab)) {
            return '';
        }

        return self::rowIds($title);
    }

    // The row is a second copy of each header, so its ids get a "-row" ending and none is repeated on the
    // page. The copy's own references follow (a label's for, aria-*, an SVG's url(#…) and href="#…"),
    // so its label still finds its field and its SVG its gradient.
    private static function rowIds(string $html): string
    {
        $ids = [];
        $find = new \WP_HTML_Tag_Processor($html);
        while ($find->next_tag()) {
            $id = $find->get_attribute('id');
            if (is_string($id) && $id !== '') {
                $ids[$id] = $id . '-row';
            }
        }

        if (!$ids) {
            return $html;
        }

        $tags = new \WP_HTML_Tag_Processor($html);
        while ($tags->next_tag()) {
            $id = $tags->get_attribute('id');
            if (is_string($id) && isset($ids[$id])) {
                $tags->set_attribute('id', $ids[$id]);
            }

            foreach (self::ID_REFERENCES as $name) {
                $value = $tags->get_attribute($name);
                if (!is_string($value) || $value === '') {
                    continue;
                }

                $refs = preg_split('/\s+/', trim($value));
                foreach ($refs as $i => $ref) {
                    if (isset($ids[$ref])) {
                        $refs[$i] = $ids[$ref];
                    }
                }
                $tags->set_attribute($name, implode(' ', $refs));
            }

            foreach ((array) $tags->get_attribute_names_with_prefix('') as $name) {
                $value = $tags->get_attribute($name);
                if (!is_string($value)) {
                    continue;
                }

                if (($name === 'href' || $name === 'xlink:href') && isset($ids[substr($value, 1)]) && strpos($value, '#') === 0) {
                    $tags->set_attribute($name, '#' . $ids[substr($value, 1)]);
                } elseif (strpos($value, 'url(') !== false) {
                    $updated = preg_replace_callback('/url\(\s*([\'"]?)#([^\'")\s]+)\1\s*\)/', function ($match) use ($ids) {
                        return isset($ids[$match[2]]) ? 'url(' . $match[1] . '#' . $ids[$match[2]] . $match[1] . ')' : $match[0];
                    }, $value);
                    if ($updated !== $value) {
                        $tags->set_attribute($name, $updated);
                    }
                }
            }
        }

        return $tags->get_updated_html();
    }

    // The tab and its title in the row use this one check, so the row always matches the printed tabs.
    // The tab and its title-row copy ask about the same WP_Block, so its header is rendered for this once.
    // Keyed by the object itself: an object id could be reused by the next block once this one is freed.
    private static $printable = null;

    private static function isPrintable(\WP_Block $tab): bool
    {
        if (self::$printable === null) {
            self::$printable = new \SplObjectStorage();
        }
        if (!self::$printable->contains($tab)) {
            self::$printable[$tab] = self::checkPrintable($tab);
        }

        return self::$printable[$tab];
    }

    private static function checkPrintable(\WP_Block $tab): bool
    {
        // The header as WordPress printed it, after every filter, so hidden blocks, blocks nested in a group
        // and a header removed with render_block_fluent-cart/tab-header all count as printed.
        $header = self::header($tab);
        $hasParts = self::hasParts($tab->parsed_block);
        if ($hasParts && $header && self::$printed && !self::$printed->contains($header)) {
            // Not rendered yet: the tab was rendered directly, not by WordPress, which renders a header first.
            $header->render();
        }
        $printed = $header ? self::take(self::$printed, $header) : '';

        return $hasParts && self::hasTitle($printed);
    }

    private static function header(\WP_Block $tab)
    {
        foreach ($tab->inner_blocks as $child) {
            if ($child->name === 'fluent-cart/tab-header') {
                return $child;
            }
        }

        return null;
    }

    // Text or something drawn (media, an embed, a background image or colour) is a title a visitor can click;
    // an empty paragraph or a lone space is not.
    private static function hasTitle(string $html): bool
    {
        if (preg_match('#<(?:img|svg|video|audio|iframe|picture|canvas|object|embed)\b#i', $html)) {
            return true;
        }

        // A Cover or Group draws with CSS: role="img", an inline background, or a preset background colour class.
        if (preg_match('#\brole\s*=\s*["\']img["\']|\bstyle\s*=\s*["\'][^"\']*background(?:-image|-color)?\s*:|\bhas-[a-z0-9-]+-background-color\b#i', $html)) {
            return true;
        }

        $text = html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES, 'UTF-8');

        return trim($text, " \t\n\r\0\x0B\xC2\xA0") !== '';
    }

    private static function isHidden(array $block): bool
    {
        return Arr::get($block, 'attrs.metadata.blockVisibility') === false;
    }

    public function renderContent($attributes, $content, $block): string
    {
        return $this->wrap('fct-tab__content', $content);
    }

    private function wrap(string $class, $content): string
    {
        return '<div ' . get_block_wrapper_attributes(['class' => $class]) . '>' . $content . '</div>';
    }

    private static function hasParts(array $tab): bool
    {
        $header = self::child($tab, 'fluent-cart/tab-header');
        $content = self::child($tab, 'fluent-cart/tab-content');

        // A hidden header or content prints nothing, so the tab could never be opened.
        return $header && $content && !self::isHidden($header) && !self::isHidden($content);
    }

    private static function child(array $tab, string $blockName): array
    {
        foreach (Arr::get($tab, 'innerBlocks', []) as $child) {
            if (Arr::get($child, 'blockName') === $blockName) {
                return $child;
            }
        }

        return [];
    }
}
