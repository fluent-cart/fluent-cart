<?php

namespace Tests\Integration\Blocks;

use lucatume\WPBrowser\TestCase\WPTestCase;

/**
 * The Tabs block: each Tab holds a Tab Header (the title: a paragraph by default, or any blocks) and a Tab Content.
 */
class TabsBlockTest extends WPTestCase
{
    public function test_child_blocks_only_live_inside_their_parent(): void
    {
        $registry = \WP_Block_Type_Registry::get_instance();

        $this->assertSame(['fluent-cart/tabs'], $registry->get_registered('fluent-cart/tab')->parent);
        $this->assertSame(['fluent-cart/tab'], $registry->get_registered('fluent-cart/tab-header')->parent);
        $this->assertSame(['fluent-cart/tab'], $registry->get_registered('fluent-cart/tab-content')->parent);
    }

    public function test_tabs_offers_only_wide_and_full_alignment(): void
    {
        // Left/right would float a block that is always full width, so it would fill the line and overflow.
        $supports = \WP_Block_Type_Registry::get_instance()->get_registered('fluent-cart/tabs')->supports;

        $this->assertSame(['wide', 'full'], $supports['align']);
    }

    public function test_tabs_print_in_order_with_title_and_content(): void
    {
        $html = $this->render($this->tab('User', 'User body') . $this->tab('Config', 'Config body') . $this->tab('Role', 'Role body'));

        $this->assertSame(3, $this->countTabs($html));
        $this->assertSame(1, substr_count($html, 'class="fct-tabs wp-block-fluent-cart-tabs"'));

        // The tabs themselves, after the title row.
        $tabs = $this->afterTitleRow($html);
        $user = strpos($tabs, '>User</p>');
        $config = strpos($tabs, '>Config</p>');
        $role = strpos($tabs, '>Role</p>');
        $userBody = strpos($tabs, 'User body');
        foreach ([$user, $config, $role, $userBody] as $position) {
            $this->assertNotFalse($position);
        }
        $this->assertTrue($user < $config && $config < $role, 'Tabs print in their saved order.');

        // The content follows its own title.
        $this->assertTrue($user < $userBody && $userBody < $config);
    }

    public function test_nothing_prints_when_every_title_is_empty(): void
    {
        $html = $this->render($this->tab('', 'First body') . $this->tab(' ', 'Second body'));

        $this->assertStringNotContainsString('fct-tabs', $html);
        $this->assertStringNotContainsString('body', $html);
    }

    public function test_title_keeps_inline_text_colour_and_formatting(): void
    {
        // The exact markup core's text-colour format saves when only a text colour is picked.
        $colour = '<mark style="background-color:rgba(0, 0, 0, 0)" class="has-inline-color has-vivid-red-color">red</mark>';
        $html = $this->render($this->tab('Hello ' . $colour . ' <kbd>K</kbd>', 'Body'));

        $this->assertStringContainsString($colour, $html);
        $this->assertStringContainsString('<kbd>K</kbd>', $html);
    }

    public function test_a_tab_with_an_empty_title_is_not_printed(): void
    {
        $html = $this->render($this->tab('User', 'User body') . $this->tab('', 'Orphan body') . $this->tab('&nbsp;', 'Space body'));

        $this->assertStringContainsString('User body', $html);
        $this->assertStringNotContainsString('Orphan body', $html);
        $this->assertStringNotContainsString('Space body', $html);
        $this->assertSame(1, $this->countTabs($html));
    }

    public function test_a_title_keeps_its_link(): void
    {
        // A title keeps whatever the owner adds; a click on a link in it follows the link.
        $html = $this->render($this->tab('<a href="https://example.test">Config</a> <strong>now</strong>', 'Config body'));

        $this->assertStringContainsString('<a href="https://example.test">Config</a> <strong>now</strong>', $this->titleRow($html));
        $this->assertStringContainsString('<a href="https://example.test">Config</a> <strong>now</strong>', $this->afterTitleRow($html));
    }

    public function test_a_tabs_block_inside_a_tab_renders_once(): void
    {
        $inner = '<!-- wp:fluent-cart/tabs -->' . $this->tab('Inner', 'Inner body') . '<!-- /wp:fluent-cart/tabs -->';
        $html = $this->render($this->tab('Outer', '', $inner));

        $this->assertSame(1, substr_count($html, 'Inner body'));
        $this->assertSame(2, substr_count($html, 'class="fct-tabs wp-block-fluent-cart-tabs"'));
        // Each Tabs block opens its own first tab.
        $this->assertSame(2, substr_count($html, 'class="fct-tab wp-block-fluent-cart-tab is-active"'));
    }

    public function test_the_first_tab_is_open_in_the_html(): void
    {
        // Open on the server, so the first tab shows before the script runs and without it.
        $html = $this->render($this->tab('', 'Skipped body') . $this->tab('User', 'User body') . $this->tab('Config', 'Config body'));

        $tabs = $this->afterTitleRow($html);
        $open = strpos($tabs, 'class="fct-tab wp-block-fluent-cart-tab is-active"');
        $this->assertNotFalse($open);
        $this->assertSame(1, substr_count($tabs, 'is-active'));
        $this->assertTrue($open < strpos($tabs, '>User</p>') && strpos($tabs, '>User</p>') < strpos($tabs, '>Config</p>'));

        // Its title in the title row is open too, and nothing else in the block is.
        $this->assertSame(['User', 'Config'], $this->rowTitles($html));
        $this->assertSame(1, substr_count($html, 'class="fct-tabs__nav-item is-active"'));
        $this->assertSame(2, substr_count($html, 'is-active'));
        preg_match('#class="fct-tabs__nav-item is-active">(.*?)</div>#s', $html, $openTitle);
        $this->assertSame('User', trim(wp_strip_all_tags($openTitle[1])));
    }

    public function test_a_hidden_tab_or_title_leaves_the_row_and_the_tabs_in_step(): void
    {
        // The block "Hide" option (metadata.blockVisibility false) on a whole tab, and on a tab's title paragraph.
        $hiddenTab = str_replace('<!-- wp:fluent-cart/tab -->', '<!-- wp:fluent-cart/tab {"metadata":{"blockVisibility":false}} -->', $this->tab('Hidden', 'Hidden body'));
        $hiddenTitle = str_replace('<!-- wp:fluent-cart/tab-header --><!-- wp:paragraph -->', '<!-- wp:fluent-cart/tab-header --><!-- wp:paragraph {"metadata":{"blockVisibility":false}} -->', $this->tab('No title', 'No title body'));
        $html = $this->render($this->tab('One', 'One body') . $hiddenTab . $hiddenTitle . $this->tab('Two', 'Two body'));

        $this->assertSame(['One', 'Two'], $this->rowTitles($html));
        $this->assertSame(2, $this->countTabs($html));
        $this->assertStringNotContainsString('Hidden body', $html);
        $this->assertStringNotContainsString('No title body', $html);
    }

    public function test_a_tab_with_a_hidden_header_or_content_is_left_out(): void
    {
        // Hiding the tab's header or content block would leave a tab nobody can open, so it is not printed.
        $hiddenHeader = str_replace('<!-- wp:fluent-cart/tab-header -->', '<!-- wp:fluent-cart/tab-header {"metadata":{"blockVisibility":false}} -->', $this->tab('No header', 'No header body'));
        $hiddenContent = str_replace('<!-- wp:fluent-cart/tab-content -->', '<!-- wp:fluent-cart/tab-content {"metadata":{"blockVisibility":false}} -->', $this->tab('No content', 'No content body'));
        $html = $this->render($this->tab('One', 'One body') . $hiddenHeader . $hiddenContent . $this->tab('Two', 'Two body'));

        $this->assertSame(['One', 'Two'], $this->rowTitles($html));
        $this->assertSame(2, $this->countTabs($html));
        $this->assertStringNotContainsString('No header', $html);
        $this->assertStringNotContainsString('No content', $html);
    }

    public function test_a_header_removed_by_a_render_filter_leaves_the_tab_out(): void
    {
        // A site or add-on may remove a header through the header block's own render filter.
        $removeTwo = function ($html) {
            return strpos($html, '>Two</p>') !== false ? '' : $html;
        };
        add_filter('render_block_fluent-cart/tab-header', $removeTwo);

        $html = $this->render($this->tab('One', 'One body') . $this->tab('Two', 'Two body') . $this->tab('Three', 'Three body'));

        remove_filter('render_block_fluent-cart/tab-header', $removeTwo);

        $this->assertSame(['One', 'Three'], $this->rowTitles($html));
        $this->assertSame(2, $this->countTabs($html));
        $this->assertStringNotContainsString('Two body', $html);
    }

    public function test_a_title_renders_once_and_the_row_shows_the_same_output(): void
    {
        // A title whose output changes on each render (a counter, a shortcode with random output).
        $renders = 0;
        $count = function ($html) use (&$renders) {
            return strpos($html, '>Count</p>') === false ? $html : str_replace('>Count<', '>Count ' . (++$renders) . '<', $html);
        };
        add_filter('render_block_core/paragraph', $count);

        $html = $this->render($this->tab('Count', 'Count body'));

        remove_filter('render_block_core/paragraph', $count);

        $this->assertSame(1, $renders);
        $this->assertSame(['Count 1'], $this->rowTitles($html));
        $this->assertStringContainsString('>Count 1</p>', $this->afterTitleRow($html));
    }

    public function test_a_title_anchor_id_is_not_repeated_in_the_row(): void
    {
        $tab = str_replace('<!-- wp:paragraph --><p>FAQ</p>', '<!-- wp:paragraph {"anchor":"faq"} --><p id="faq">FAQ</p>', $this->tab('FAQ', 'FAQ body'));
        $html = $this->render($tab);

        $this->assertSame(['FAQ'], $this->rowTitles($html));
        $this->assertSame(1, substr_count($html, 'id="faq"'));
    }

    public function test_the_title_row_lists_every_printed_title_in_order(): void
    {
        // One row of titles for a wide block; it skips a tab with an empty title, like the tabs below it.
        $html = $this->render($this->tab('User', 'User body') . $this->tab('', 'Orphan body') . $this->tab('<a href="https://example.test">Config</a>', 'Config body'));

        $this->assertSame(1, substr_count($html, 'class="fct-tabs__nav"'));
        $this->assertSame(['User', 'Config'], $this->rowTitles($html));
        // The row comes before the tabs.
        $this->assertTrue(strpos($html, 'class="fct-tabs__nav"') < strpos($html, 'class="fct-tab wp-block-fluent-cart-tab'));
    }

    public function test_the_title_row_holds_the_underline_bar(): void
    {
        $html = $this->render($this->tab('User', 'User body') . $this->tab('Config', 'Config body'));

        // One bar per row, after the titles and hidden from screen readers; the script slides it under the open title.
        $this->assertSame(1, substr_count($html, '<div class="fct-tabs__nav-bar" aria-hidden="true"></div></div>'));
        $this->assertSame(['User', 'Config'], $this->rowTitles($html));
    }

    public function test_a_nested_tabs_block_keeps_its_titles_in_its_own_row(): void
    {
        $inner = '<!-- wp:fluent-cart/tabs -->' . $this->tab('Inner A', 'Inner A body') . $this->tab('Inner B', 'Inner B body') . '<!-- /wp:fluent-cart/tabs -->';
        $html = $this->render($this->tab('Outer', 'Outer body') . $this->tab('Nested', '', $inner));

        // Two rows in document order: the outer row holds only the outer titles, the inner row sits in the Nested tab.
        $this->assertSame(2, substr_count($html, 'class="fct-tabs__nav"'));
        $this->assertSame(['Outer', 'Nested', 'Inner A', 'Inner B'], $this->rowTitles($html));
    }

    public function test_a_heading_title_prints_in_the_row(): void
    {
        $html = $this->render($this->tabWithHeader('<!-- wp:heading --><h2 class="wp-block-heading">Specs</h2><!-- /wp:heading -->', 'Specs body'));

        $this->assertSame(['Specs'], $this->rowTitles($html));
        $this->assertSame(1, $this->countTabs($html));
        $this->assertStringContainsString('<h2 class="wp-block-heading">Specs</h2>', $this->titleRow($html));
    }

    public function test_an_image_only_title_counts_as_a_title(): void
    {
        $html = $this->render($this->tabWithHeader($this->image('icon.png'), 'Icon body') . $this->tab('Text', 'Text body'));

        $this->assertSame(2, $this->countTabs($html));
        $this->assertStringContainsString('Icon body', $html);
        $this->assertSame(['', 'Text'], $this->rowTitles($html));
        $this->assertStringContainsString('icon.png', $this->titleRow($html));
    }

    public function test_a_row_group_title_prints_its_image_and_text(): void
    {
        $group = '<!-- wp:group {"layout":{"type":"flex","flexWrap":"nowrap"}} --><div class="wp-block-group">'
            . $this->image('star.png') . '<!-- wp:paragraph --><p>Reviews</p><!-- /wp:paragraph -->'
            . '</div><!-- /wp:group -->';
        $html = $this->render($this->tabWithHeader($group, 'Reviews body'));

        $this->assertSame(1, $this->countTabs($html));
        $this->assertSame(['Reviews'], $this->rowTitles($html));
        $this->assertStringContainsString('star.png', $this->titleRow($html));
    }

    public function test_a_video_audio_or_embed_only_title_counts_as_a_title(): void
    {
        $media = [
            'video' => '<!-- wp:video --><figure class="wp-block-video"><video controls src="https://example.test/clip.mp4"></video></figure><!-- /wp:video -->',
            'audio' => '<!-- wp:audio --><figure class="wp-block-audio"><audio controls src="https://example.test/clip.mp3"></audio></figure><!-- /wp:audio -->',
            'embed' => '<!-- wp:html --><iframe src="https://example.test/embed" title="Clip"></iframe><!-- /wp:html -->',
        ];

        foreach ($media as $kind => $header) {
            $html = $this->render($this->tabWithHeader($header, 'Body of ' . $kind) . $this->tab('Text', 'Text body'));

            $this->assertSame(2, $this->countTabs($html), $kind . ' title');
            $this->assertStringContainsString('Body of ' . $kind, $html);
        }
    }

    public function test_a_cover_only_title_counts_as_a_title(): void
    {
        $img = 'https://example.test/cover.jpg';
        $covers = [
            // A fixed or repeated background draws the image with CSS, on an element marked role="img".
            'fixed background' => '<!-- wp:cover {"url":"' . $img . '","hasParallax":true,"dimRatio":0} --><div class="wp-block-cover has-parallax"><span aria-hidden="true" class="wp-block-cover__background has-background-dim-0 has-background-dim"></span><div role="img" class="wp-block-cover__image-background has-parallax" style="background-position:50% 50%;background-image:url(' . $img . ')"></div><div class="wp-block-cover__inner-container"></div></div><!-- /wp:cover -->',
            'custom colour'    => '<!-- wp:cover {"customOverlayColor":"#c00","isDark":false} --><div class="wp-block-cover"><span aria-hidden="true" class="wp-block-cover__background has-background-dim-100 has-background-dim" style="background-color:#c00"></span><div class="wp-block-cover__inner-container"></div></div><!-- /wp:cover -->',
            'preset colour'    => '<!-- wp:cover {"overlayColor":"vivid-red","isDark":false} --><div class="wp-block-cover"><span aria-hidden="true" class="wp-block-cover__background has-vivid-red-background-color has-background-dim-100 has-background-dim"></span><div class="wp-block-cover__inner-container"></div></div><!-- /wp:cover -->',
        ];

        foreach ($covers as $kind => $header) {
            $html = $this->render($this->tabWithHeader($header, 'Body of ' . $kind) . $this->tab('Text', 'Text body'));

            $this->assertSame(2, $this->countTabs($html), $kind . ' cover title');
            $this->assertStringContainsString('Body of ' . $kind, $html);
        }
    }

    public function test_a_heading_title_keeps_its_link(): void
    {
        $html = $this->render($this->tabWithHeader('<!-- wp:heading --><h2 class="wp-block-heading"><a href="https://example.test">Specs</a></h2><!-- /wp:heading -->', 'Specs body'));

        $this->assertSame(2, substr_count($html, '<a href="https://example.test">Specs</a>'));
        $this->assertSame(['Specs'], $this->rowTitles($html));
    }

    public function test_a_header_with_every_block_hidden_is_left_out(): void
    {
        $hidden = '<!-- wp:heading {"metadata":{"blockVisibility":false}} --><h2 class="wp-block-heading">Gone</h2><!-- /wp:heading -->'
            . str_replace('<!-- wp:image {', '<!-- wp:image {"metadata":{"blockVisibility":false},', $this->image('gone.png'));
        $html = $this->render($this->tab('One', 'One body') . $this->tabWithHeader($hidden, 'Gone body'));

        $this->assertSame(['One'], $this->rowTitles($html));
        $this->assertSame(1, $this->countTabs($html));
        $this->assertStringNotContainsString('Gone body', $html);
    }

    public function test_a_label_in_a_row_title_still_points_to_its_own_field(): void
    {
        $search = '<!-- wp:search {"label":"Search","buttonText":"Search"} /-->';
        $html = $this->render($this->tabWithHeader('<!-- wp:paragraph --><p>Find</p><!-- /wp:paragraph -->' . $search, 'Find body'));

        $items = $this->rowItems($html);
        $this->assertSame(1, count($items));
        $label = (new \DOMXPath($items[0]->ownerDocument))->query('.//label[@for]', $items[0])->item(0);
        $this->assertNotFalse($label ? $label : false);

        // The label's field is in the same title copy, so a click on the visible label focuses the visible field.
        $for = $label->getAttribute('for');
        $field = (new \DOMXPath($items[0]->ownerDocument))->query('.//*[@id="' . $for . '"]', $items[0])->item(0);
        $this->assertNotFalse($field ? $field : false, 'The row label points to a field in the row.');
        // And no id appears twice on the page.
        preg_match_all('/\sid="([^"]+)"/', $html, $ids);
        $this->assertSame(count($ids[1]), count(array_unique($ids[1])));
    }

    public function test_an_inline_svg_in_a_row_title_keeps_its_own_gradient_and_shapes(): void
    {
        $svg = '<svg viewBox="0 0 10 10"><defs><linearGradient id="fct-g"><stop offset="0" stop-color="#f00"/></linearGradient>'
            . '<path id="fct-shape" d="M0 0h10v10z"/></defs><rect width="10" height="10" fill="url(#fct-g)" style="stroke: url(#fct-g)"/><use href="#fct-shape"/></svg>';
        $html = $this->render($this->tabWithHeader('<!-- wp:html -->' . $svg . '<!-- /wp:html --><!-- wp:paragraph --><p>Rated</p><!-- /wp:paragraph -->', 'Rated body'));

        $row = $this->titleRow($html);
        // Every reference in the row copy points to an element in that same copy.
        foreach (['fill="url(#fct-g-row)"', 'stroke: url(#fct-g-row)', 'href="#fct-shape-row"', 'id="fct-g-row"', 'id="fct-shape-row"'] as $expected) {
            $this->assertStringContainsString($expected, $row);
        }
        $this->assertStringNotContainsString('url(#fct-g)', $row);
    }

    public function test_a_filter_can_add_remove_and_reorder_tabs(): void
    {
        $tabs = $this->tab('Description', 'Description body') . $this->tab('Reviews', 'Reviews body') . $this->tab('Shipping', 'Shipping body');

        // Add a tab at the end.
        $html = $this->renderWithTabsFilter($tabs, function ($items) {
            $items[] = ['title' => 'Size guide', 'content' => '<p>Size body</p>'];
            return $items;
        });
        $this->assertSame(['Description', 'Reviews', 'Shipping', 'Size guide'], $this->rowTitles($html));
        $this->assertSame(4, $this->countTabs($html));
        $this->assertStringContainsString('<p>Size body</p>', $html);

        // Remove the first saved tab: the next one is open.
        $html = $this->renderWithTabsFilter($tabs, function ($items) {
            unset($items[0]);
            return $items;
        });
        $this->assertSame(['Reviews', 'Shipping'], $this->rowTitles($html));
        $this->assertStringNotContainsString('Description body', $html);
        preg_match('#class="fct-tabs__nav-item is-active">(.*?)</div>#s', $html, $open);
        $this->assertSame('Reviews', trim(wp_strip_all_tags($open[1])));
        $this->assertSame(1, substr_count($this->afterTitleRow($html), 'is-active'));

        // Reorder.
        $html = $this->renderWithTabsFilter($tabs, function ($items) {
            return array_reverse($items);
        });
        $this->assertSame(['Shipping', 'Reviews', 'Description'], $this->rowTitles($html));
        $tabsPart = $this->afterTitleRow($html);
        $this->assertTrue(strpos($tabsPart, 'Shipping body') < strpos($tabsPart, 'Description body'));

        // Remove every tab: nothing prints.
        $html = $this->renderWithTabsFilter($tabs, function () {
            return [];
        });
        $this->assertSame('', trim($html));
    }

    public function test_the_tabs_filter_data_targets_one_block(): void
    {
        $data = null;
        $html = $this->renderWithTabsFilter($this->tab('Description', 'Description body'), function ($items, $filterData) use (&$data) {
            $data = $filterData;
            if (strpos((string) ($filterData['attributes']['className'] ?? ''), 'product-tabs') !== false) {
                $items[] = ['title' => 'FAQ', 'content' => '<p>FAQ body</p>'];
            }
            return $items;
        }, ['className' => 'product-tabs']);

        $this->assertSame(['Description', 'FAQ'], $this->rowTitles($html));
        $this->assertTrue($data['block'] instanceof \WP_Block);
        $this->assertSame('fluent-cart/tabs', $data['block']->name);
        $this->assertSame('product-tabs', $data['attributes']['className']);
    }

    public function test_a_tab_added_by_the_filter_follows_the_title_rules(): void
    {
        $html = $this->renderWithTabsFilter($this->tab('Description', 'Description body'), function ($items) {
            $items[] = ['title' => '', 'content' => '<p>No title body</p>'];
            $items[] = ['title' => '<a href="https://example.test">Find</a> <label for="q">Q</label><input id="q">', 'content' => '<p>Find body</p>'];
            $items[] = 'not a tab';
            $items[] = (object) ['title' => 'Object', 'content' => '<p>Object body</p>'];
            $items[] = ['title' => ['Array'], 'content' => '<p>Array body</p>'];
            $items[] = ['title' => 'Bad html', 'html' => new \stdClass()];
            return $items;
        });

        $this->assertSame(['Description', 'Find Q'], $this->rowTitles($html));
        $this->assertStringNotContainsString('No title body', $html);
        $this->assertSame(2, substr_count($html, '<a href="https://example.test">Find</a>'));
        $this->assertStringContainsString('for="q-row"', $this->titleRow($html));
        // The tab's own header keeps the plain ids; the row copy gets "-row".
        $this->assertSame(1, substr_count($html, 'id="q"'));
    }

    public function test_a_tab_render_filter_still_changes_or_removes_a_tab(): void
    {
        // A site or plugin filter on the Tab block's output is kept, as WordPress printed it.
        $mark = function ($html) {
            if (strpos($html, 'Reviews body') !== false) {
                return '';
            }
            return str_replace('class="fct-tab ', 'data-marked="1" class="fct-tab ', $html);
        };
        add_filter('render_block_fluent-cart/tab', $mark);
        $html = $this->render($this->tab('Description', 'Description body') . $this->tab('Reviews', 'Reviews body'));
        remove_filter('render_block_fluent-cart/tab', $mark);

        $this->assertStringContainsString('data-marked="1"', $html);
        $this->assertStringNotContainsString('Reviews body', $html);
        $this->assertSame(['Description'], $this->rowTitles($html));
    }

    public function test_a_tab_render_filter_added_later_at_the_last_priority_still_applies(): void
    {
        // Another plugin's filter, added after FluentCart's at the same last priority.
        $mark = function ($html) {
            return str_replace('class="fct-tab ', 'data-late="1" class="fct-tab ', $html);
        };
        $drop = function ($html) {
            return strpos($html, 'Reviews body') !== false ? '' : $html;
        };
        add_filter('render_block_fluent-cart/tab', $mark, PHP_INT_MAX);
        add_filter('render_block_fluent-cart/tab', $drop, PHP_INT_MAX);
        $html = $this->render($this->tab('Description', 'Description body') . $this->tab('Reviews', 'Reviews body'));
        remove_filter('render_block_fluent-cart/tab', $mark, PHP_INT_MAX);
        remove_filter('render_block_fluent-cart/tab', $drop, PHP_INT_MAX);

        $this->assertStringContainsString('data-late="1"', $html);
        $this->assertStringNotContainsString('Reviews body', $html);
        $this->assertSame(['Description'], $this->rowTitles($html));
    }

    public function test_a_tab_id_prints_once_on_the_tab(): void
    {
        $html = $this->render($this->tab('Description', 'Description body') . $this->tabWithId('Shipping', 'Shipping body', 'shipping'));

        // On the tab itself, so a link to #shipping can open it; not on its copy in the title row.
        $this->assertSame(1, $this->countId($html, 'shipping'));
        $this->assertSame('fct-tab', $this->classesOfId($html, 'shipping')[0] ?? '');
        $this->assertSame(0, $this->countId($this->titleRow($html), 'shipping'));
    }

    public function test_the_tabs_filter_passes_and_accepts_tab_ids(): void
    {
        $seen = [];
        $html = $this->renderWithTabsFilter(
            $this->tab('Description', 'Description body') . $this->tabWithId('Shipping', 'Shipping body', 'shipping'),
            function ($tabs) use (&$seen) {
                $seen = array_column($tabs, 'id');
                // Remove a tab by its id, then add tabs with an id, a repeated id and an empty one.
                $tabs = array_values(array_filter($tabs, function ($tab) {
                    return $tab['id'] !== 'shipping';
                }));
                $tabs[] = ['id' => 'size-guide', 'title' => 'Size guide', 'content' => '<p>Size body</p>'];
                $tabs[] = ['id' => 'size-guide', 'title' => 'Again', 'content' => '<p>Again body</p>'];
                $tabs[] = ['id' => '  ', 'title' => 'Blank', 'content' => '<p>Blank body</p>'];
                return $tabs;
            }
        );

        $this->assertSame(['', 'shipping'], $seen);
        $this->assertSame(['Description', 'Size guide', 'Again', 'Blank'], $this->rowTitles($html));
        $this->assertStringNotContainsString('Shipping body', $html);
        // The first tab keeps the id; a repeat or a blank id prints the tab without one.
        $this->assertSame(1, $this->countId($html, 'size-guide'));
        $this->assertSame('fct-tab', $this->classesOfId($html, 'size-guide')[0] ?? '');
        $this->assertStringNotContainsString('id=""', $html);
    }

    public function test_a_title_row_item_names_its_tab_id(): void
    {
        $html = $this->render(
            $this->tab('Description', 'Description body')
            . $this->tabWithId('Shipping', 'Shipping body', 'shipping')
            . $this->tabWithId('Copy', 'Copy body', 'shipping')
        );

        // Only the tab that has the id: no data-tab-id without one, or on a tab whose repeated id was removed.
        $this->assertSame(['', 'shipping', ''], array_map(function ($item) {
            return $item->getAttribute('data-tab-id');
        }, $this->rowItems($html)));
    }

    public function test_a_tab_gets_its_id_when_wordpress_does_not_print_it(): void
    {
        // Rendered outside a block render, WordPress adds no anchor, as before 7.0: the tab adds it, once.
        $block = new \WP_Block(parse_blocks($this->tabWithId('Shipping', 'Shipping body', 'shipping'))[0]);
        $html = (new \FluentCart\App\Hooks\Handlers\BlockEditors\Tabs\InnerBlocks\InnerBlocks())->renderTab(['anchor' => 'shipping'], '<p>Body</p>', $block);

        $this->assertSame(1, $this->countId($html, 'shipping'));
        $this->assertSame('fct-tab', $this->classesOfId($html, 'shipping')[0] ?? '');
    }

    public function test_a_repeated_id_is_removed_from_the_tab_wrapper(): void
    {
        $html = \FluentCart\App\Hooks\Handlers\BlockEditors\Tabs\InnerBlocks\InnerBlocks::withoutId(
            '<span id="before"></span><div id="shipping" class="fct-tab wp-block-fluent-cart-tab"><p>Body</p></div>'
        );

        $this->assertSame(1, $this->countId($html, 'before'));
        $this->assertSame(0, $this->countId($html, 'shipping'));
    }

    public function test_a_repeated_tab_id_prints_once(): void
    {
        // Duplicate in the editor copies the anchor, so two saved tabs can share it.
        $html = $this->render($this->tabWithId('Shipping', 'First body', 'shipping') . $this->tabWithId('Copy', 'Copy body', 'shipping'));
        $this->assertSame(1, $this->countId($html, 'shipping'));
        $this->assertStringContainsString('Copy body', $html);

        // An added tab that takes the id first leaves the saved tab without it.
        $html = $this->renderWithTabsFilter($this->tabWithId('Shipping', 'Saved body', 'shipping'), function ($tabs) {
            array_unshift($tabs, ['id' => 'shipping', 'title' => 'Added', 'content' => '<p>Added body</p>']);
            return $tabs;
        });
        $this->assertSame(1, $this->countId($html, 'shipping'));
        $this->assertStringContainsString('Saved body', $html);
    }

    public function test_an_added_tab_id_is_cleaned_like_the_editor_field(): void
    {
        $html = $this->renderWithTabsFilter($this->tab('Description', 'Description body'), function ($tabs) {
            $tabs[] = ['id' => 'size guide#2', 'title' => 'Size guide', 'content' => '<p>Size body</p>'];
            return $tabs;
        });

        $this->assertSame('fct-tab', $this->classesOfId($html, 'size-guide-2')[0] ?? '');
    }

    public function test_the_tab_block_stores_its_id_in_the_block_comment(): void
    {
        // Declared, so WordPress before 7.0 does not read it from the saved HTML, where a tab has no wrapper.
        $type = \WP_Block_Type_Registry::get_instance()->get_registered('fluent-cart/tab');
        $this->assertSame(['type' => 'string'], $type->attributes['anchor'] ?? null);
    }

    public function test_tab_assets_load_only_when_the_block_prints(): void
    {
        wp_dequeue_style('fluent-cart-tabs');
        wp_dequeue_script('fluent-cart-tabs');

        $this->render($this->tab('', 'Hidden body'));
        $this->assertFalse(wp_style_is('fluent-cart-tabs', 'enqueued'));
        $this->assertFalse(wp_script_is('fluent-cart-tabs', 'enqueued'));

        $this->render($this->tab('User', 'User body'));
        $this->assertTrue(wp_style_is('fluent-cart-tabs', 'enqueued'));
        $this->assertTrue(wp_script_is('fluent-cart-tabs', 'enqueued'));
    }

    // Tab wrappers, open or not.
    private function countTabs(string $html): int
    {
        return preg_match_all('/class="fct-tab wp-block-fluent-cart-tab(?: is-active)?"/', $html);
    }

    // The block's HTML from its first tab on, so the title row's copies of the titles are left out.
    private function afterTitleRow(string $html): string
    {
        $first = strpos($html, 'class="fct-tab wp-block-fluent-cart-tab');
        $this->assertNotFalse($first);

        return substr($html, $first);
    }

    // Title text of every title-row item, in document order. A DOM walk, since a title may hold a group's div.
    private function rowTitles(string $html): array
    {
        $titles = [];
        foreach ($this->rowItems($html) as $item) {
            $titles[] = trim(preg_replace('/\s+/u', ' ', $item->textContent));
        }

        return $titles;
    }

    // The HTML of every title-row item, joined.
    private function titleRow(string $html): string
    {
        $out = '';
        foreach ($this->rowItems($html) as $item) {
            $out .= $item->ownerDocument->saveHTML($item);
        }

        return $out;
    }

    private function rowItems(string $html): array
    {
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();
        $xpath = new \DOMXPath($dom);

        return iterator_to_array($xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " fct-tabs__nav-item ")]'));
    }

    private function image(string $file): string
    {
        return '<!-- wp:image {"width":"24px","sizeSlug":"full"} --><figure class="wp-block-image size-full is-resized"><img src="https://example.test/' . $file . '" alt="" style="width:24px"/></figure><!-- /wp:image -->';
    }

    // How many elements have this id (an id attribute, not data-tab-id).
    private function countId(string $html, string $id): int
    {
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();

        return (new \DOMXPath($dom))->query('//*[@id="' . $id . '"]')->length;
    }

    // The classes of the element with this id, in order.
    private function classesOfId(string $html, string $id): array
    {
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();
        $element = (new \DOMXPath($dom))->query('//*[@id="' . $id . '"]')->item(0);

        return $element ? preg_split('/\s+/', trim($element->getAttribute('class'))) : [];
    }

    // A tab with an HTML anchor, saved as the editor saves it: the anchor attribute on the Tab block.
    private function tabWithId(string $title, string $body, string $id): string
    {
        return str_replace('<!-- wp:fluent-cart/tab -->', '<!-- wp:fluent-cart/tab ' . serialize_block_attributes(['anchor' => $id]) . ' -->', $this->tab($title, $body));
    }

    private function renderWithTabsFilter(string $tabs, callable $filter, array $attributes = []): string
    {
        add_filter('fluent_cart/tabs/items', $filter, 10, 2);
        $open = $attributes ? '<!-- wp:fluent-cart/tabs ' . serialize_block_attributes($attributes) . ' -->' : '<!-- wp:fluent-cart/tabs -->';
        $html = do_blocks($open . $tabs . '<!-- /wp:fluent-cart/tabs -->');
        remove_filter('fluent_cart/tabs/items', $filter, 10);

        return $html;
    }

    private function render(string $tabs): string
    {
        return do_blocks('<!-- wp:fluent-cart/tabs -->' . $tabs . '<!-- /wp:fluent-cart/tabs -->');
    }

    // Same markup the editor saves: every block's save() is only its inner blocks.
    private function tab(string $title, string $body, string $extra = ''): string
    {
        return $this->tabWithHeader('<!-- wp:paragraph --><p>' . $title . '</p><!-- /wp:paragraph -->', $body, $extra);
    }

    private function tabWithHeader(string $headerBlocks, string $body, string $extra = ''): string
    {
        $content = $body === '' ? '' : '<!-- wp:paragraph --><p>' . $body . '</p><!-- /wp:paragraph -->';

        return '<!-- wp:fluent-cart/tab -->'
            . '<!-- wp:fluent-cart/tab-header -->' . $headerBlocks . '<!-- /wp:fluent-cart/tab-header -->'
            . '<!-- wp:fluent-cart/tab-content -->' . $content . $extra . '<!-- /wp:fluent-cart/tab-content -->'
            . '<!-- /wp:fluent-cart/tab -->';
    }
}
