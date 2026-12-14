<?php

namespace FluentCart\App\Hooks\Handlers\BlockEditors\Tabs;

use FluentCart\App\Hooks\Handlers\BlockEditors\BlockEditor;
use FluentCart\App\Hooks\Handlers\BlockEditors\Tabs\InnerBlocks\InnerBlocks;
use FluentCart\App\Services\Translations\TransStrings;
use FluentCart\App\Vite;

class TabsBlockEditor extends BlockEditor
{
    protected static string $editorName = 'tabs';

    public function init(): void
    {
        parent::init();

        InnerBlocks::register();
    }

    public function supports(): array
    {
        return array_merge(parent::supports(), [
            'html'  => false,
            // Left/right would float a block that is always full width, so it would fill the line and overflow.
            'align' => ['wide', 'full'],
        ]);
    }

    public function getScripts(): array
    {
        return [
            [
                'source'       => 'admin/BlockEditor/Tabs/TabsBlockEditor.jsx',
                'dependencies' => ['wp-blocks', 'wp-components', 'wp-block-editor', 'wp-data', 'wp-element', 'wp-i18n']
            ]
        ];
    }

    public function getStyles(): array
    {
        return [
            'public/tabs/style/tabs.scss',
            'admin/BlockEditor/Tabs/style/tabs-block-editor.scss'
        ];
    }

    public function localizeData(): array
    {
        return [
            $this->getLocalizationKey()     => [
                'slug'        => $this->slugPrefix,
                'name'        => static::getEditorName(),
                'title'       => __('Tabs', 'fluent-cart'),
                'description' => __('Show content in tabs. Each tab has a title and its own content.', 'fluent-cart'),
            ],
            'fluent_cart_block_translation' => TransStrings::blockStrings(),
        ];
    }

    public function render(array $shortCodeAttribute, $block = null, $content = null): string
    {
        $tabs = $block instanceof \WP_Block ? $this->tabs($shortCodeAttribute, $block) : [];
        if (!$tabs) {
            return '';
        }

        $html = static::wrapUnlessEmpty(
            get_block_wrapper_attributes(['class' => 'fct-tabs']),
            $this->titleRow($tabs) . $this->openFirstTab(implode('', array_column($tabs, 'html')))
        );

        if ($html !== '') {
            Vite::enqueueStyle('fluent-cart-tabs', 'public/tabs/style/tabs.scss');
            Vite::enqueueScript('fluent-cart-tabs', 'public/tabs/tabs.js', [], null, true);
        }

        return $html;
    }

    // The tabs to print, in order: each ['id' => '' or the tab's id, 'title' => row title HTML, 'html' => the tab's HTML].
    private function tabs(array $attributes, \WP_Block $block): array
    {
        $tabs = [];
        foreach ($block->inner_blocks as $tab) {
            $title = InnerBlocks::titleHtml($tab);
            $html = InnerBlocks::printedTab($tab);
            if ($title !== '' && $html !== '') {
                $anchor = $tab->attributes['anchor'] ?? '';
                $tabs[] = ['id' => is_string($anchor) ? $anchor : '', 'title' => $title, 'html' => $html];
            }
        }

        // Add, remove or reorder the tabs on the page. Add a tab as ['title' => HTML, 'content' => HTML],
        // with an optional 'id' that a link (#id) opens. A saved tab is ['id', 'title', 'html']: find it by
        // its id, move or remove it, but do not build its 'html' yourself.
        $tabs = apply_filters('fluent_cart/tabs/items', $tabs, [
            'attributes' => $attributes,
            'block'      => $block,
        ]);

        $printed = [];
        $usedIds = [];
        foreach ((array) $tabs as $tab) {
            // Anything but the two shapes above is skipped, so a wrong value cannot break the page.
            if (!is_array($tab)) {
                continue;
            }
            if (isset($tab['content']) && is_string($tab['content'])) {
                // Spaces and # become -, like the editor's ID field.
                $id = is_string($tab['id'] ?? null) ? preg_replace('/[\s#]/', '-', trim($tab['id'])) : '';
                $tab = InnerBlocks::newTab(is_string($tab['title'] ?? null) ? $tab['title'] : '', $tab['content'], $id);
            }
            if (isset($tab['title'], $tab['html']) && is_string($tab['title']) && is_string($tab['html'])
                && $tab['title'] !== '' && $tab['html'] !== '') {
                // An id may appear once on a page (a duplicated tab copies it): a repeat is removed, the tab still prints.
                $id = is_string($tab['id'] ?? null) ? $tab['id'] : '';
                if ($id !== '' && isset($usedIds[$id])) {
                    $tab['html'] = InnerBlocks::withoutId($tab['html']);
                    $id = '';
                }
                $usedIds[$id] = true;
                $printed[] = ['id' => $id, 'title' => $tab['title'], 'html' => $tab['html']];
            }
        }

        return $printed;
    }

    // All titles in one row that scrolls sideways in a wide block. Each tab keeps its own title for the accordion.
    private function titleRow(array $tabs): string
    {
        $items = '';
        foreach ($tabs as $tab) {
            // The first printed tab is open, so its title is too. data-tab-id: the tab's id, for custom CSS or JS
            // (an id itself may appear once on a page, and the tab has it).
            $items .= '<div class="fct-tabs__nav-item' . ($items === '' ? ' is-active' : '') . '"'
                . ($tab['id'] === '' ? '' : ' data-tab-id="' . esc_attr($tab['id']) . '"') . '>' . $tab['title'] . '</div>';
        }

        // The bar is the open title's underline: the script slides it to the title opened.
        return $items === '' ? '' : '<div class="fct-tabs__nav">' . $items . '<div class="fct-tabs__nav-bar" aria-hidden="true"></div></div>';
    }

    // The first tab is open in the HTML, so it shows before the script runs and without it.
    private function openFirstTab(string $content): string
    {
        $processor = new \WP_HTML_Tag_Processor($content);

        // Nested Tabs sit inside a tab's content, so the first match is always this block's own first tab.
        if ($processor->next_tag(['class_name' => 'fct-tab'])) {
            $processor->add_class('is-active');
        }

        return $processor->get_updated_html();
    }
}
