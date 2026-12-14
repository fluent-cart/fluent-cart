/**
 * Tabs block. Each tab (.fct-tab) holds its title (.fct-tab__header) and its content (.fct-tab__content).
 * A wide block also has a title row (.fct-tabs__nav) with one title per tab, in the same order.
 * Title number N opens tab number N. The CSS shows the content of the tab that has "is-active".
 * Titles are divs, not buttons, because a title is a <p> and a <p> may not sit inside a <button>.
 */
let idCount = 0;

// Skip a number already used on the page, so aria-controls always points at this tab's content.
function uniqueId() {
    let id;
    do {
        id = 'fct-tab-content-' + (++idCount);
    } while (document.getElementById(id));
    return id;
}

class FluentCartTabs {
    constructor(root) {
        this.tabs = this.own(root, '.fct-tab');
        this.rowTitles = this.own(root, '.fct-tabs__nav > .fct-tabs__nav-item');

        // Title N belongs to tab N only when the row has one title per tab. If not (e.g. a block
        // filter hid a tab), drop the row so each tab's own title shows and works instead.
        if (this.rowTitles.length !== this.tabs.length) {
            this.own(root, '.fct-tabs__nav').forEach((row) => row.remove());
            this.rowTitles = [];
        }

        // An id may appear once on a page. The server checks one Tabs block; a copied block can repeat an id,
        // so a tab whose id an earlier element already has loses it, and its title its data-tab-id.
        this.tabs.forEach((tab, number) => {
            if (tab.id && document.getElementById(tab.id) !== tab) {
                tab.removeAttribute('id');
                if (this.rowTitles[number]) {
                    this.rowTitles[number].removeAttribute('data-tab-id');
                }
            }
        });

        this.tabs.forEach((tab, number) => this.setupTab(tab, number));

        // The open title's underline: the row's bar (printed by the server) slides to the title opened.
        this.row = this.rowTitles.length ? this.rowTitles[0].parentElement : null;
        this.bar = this.row ? this.own(this.row, '.fct-tabs__nav-bar')[0] : null;

        // Start with the tab the server marked open, else the first.
        const start = this.tabs.findIndex((tab) => tab.classList.contains('is-active'));
        this.open(start === -1 ? 0 : start);

        // The bar shows once it has its place, so it does not slide in on load. Titles change size as fonts load.
        if (this.bar) {
            this.row.classList.add('fct-tabs__nav--slide');
            const resize = new window.ResizeObserver(() => this.moveBar());
            [this.row, ...this.rowTitles].forEach((el) => resize.observe(el));
        }
    }

    // Put the bar under the open title. A row that was hidden (accordion, a closed outer tab) gets the bar
    // in place, not sliding from where it was.
    moveBar() {
        const title = this.rowTitles.find((rowTitle) => rowTitle.classList.contains('is-active'));
        if (!this.bar || !title || !this.row.offsetWidth) {
            this.barHidden = true;
            return;
        }

        this.bar.classList.toggle('is-still', !!this.barHidden);
        this.barHidden = false;
        // offsetLeft is from the row's start, so the bar scrolls with the titles (RTL too).
        this.bar.style.width = title.offsetWidth + 'px';
        this.bar.style.transform = 'translateX(' + title.offsetLeft + 'px)';
    }

    // This block's own children only; :scope > skips a Tabs block nested in a tab.
    own(el, selector) {
        return Array.from(el.querySelectorAll(':scope > ' + selector));
    }

    header(number) {
        return this.own(this.tabs[number], '.fct-tab__header')[0];
    }

    // Both titles of tab `number` (its own header and its title in the row) open tab `number`.
    setupTab(tab, number) {
        const content = this.own(tab, '.fct-tab__content')[0];
        if (!this.header(number) || !content) {
            return;
        }

        if (!content.id) {
            content.id = uniqueId();
        }

        this.makeButton(this.header(number), content.id, () => this.open(number));

        const rowTitle = this.rowTitles[number];
        if (rowTitle) {
            this.makeButton(rowTitle, content.id, () => {
                this.open(number);
                this.reveal(rowTitle);
            });
        }
    }

    // Scroll only the row (never the page) so a half hidden title shows in full. Screen positions work for RTL too.
    reveal(rowTitle) {
        const row = rowTitle.parentElement.getBoundingClientRect();
        const title = rowTitle.getBoundingClientRect();

        if (title.left < row.left) {
            rowTitle.parentElement.scrollBy({left: title.left - row.left});
        } else if (title.right > row.right) {
            rowTitle.parentElement.scrollBy({left: title.right - row.right});
        }
    }

    // Make a title act as a button: click, Enter or Space calls onOpen.
    makeButton(title, contentId, onOpen) {
        title.setAttribute('role', 'button');
        title.setAttribute('tabindex', '0');
        title.setAttribute('aria-controls', contentId);

        // A click on a control in the title opens the tab too; the control still gets the click (opening never closes).
        title.addEventListener('click', onOpen);
        title.addEventListener('keydown', (event) => {
            if ((event.key === 'Enter' || event.key === ' ') && !this.inControl(title, event.target)) {
                event.preventDefault();
                onOpen();
            }
        });
    }

    // A title can hold blocks with their own controls (a search form, a video); their keys stay theirs.
    inControl(title, target) {
        const control = target.closest && target.closest('a, button, input, select, textarea, summary, label, video, audio, iframe, [contenteditable], [tabindex]');

        return !!control && control !== title && title.contains(control);
    }

    // Open the tab that is `target` or holds it (a tab inside a nested Tabs block opens its outer tab too).
    openTabHolding(target) {
        const number = this.tabs.findIndex((tab) => tab.contains(target));
        if (number === -1) {
            return false;
        }

        this.open(number);
        if (this.rowTitles[number]) {
            this.reveal(this.rowTitles[number]);
        }
        return true;
    }

    // Open tab `number`: that tab and its row title get "is-active", all others lose it.
    open(number) {
        this.tabs.forEach((tab, i) => {
            const isOpen = i === number;

            tab.classList.toggle('is-active', isOpen);
            if (this.header(i)) {
                this.header(i).setAttribute('aria-expanded', String(isOpen));
            }

            const rowTitle = this.rowTitles[i];
            if (rowTitle) {
                rowTitle.classList.toggle('is-active', isOpen);
                rowTitle.setAttribute('aria-expanded', String(isOpen));
            }
        });
        this.moveBar();
    }
}

// A link to #id opens the tab with that id (its HTML anchor), or the tab that holds the element with it.
// The browser could not scroll to it while the tab was closed, so scroll once it is open. True when a tab opened.
function openFromLink() {
    const hash = window.location.hash.slice(1);
    // Like the browser: the id as written first, then decoded (a bad % code is not an error).
    let target = hash ? document.getElementById(hash) : null;
    if (!target && hash) {
        try {
            target = document.getElementById(decodeURIComponent(hash));
        } catch (e) {
            return false;
        }
    }
    if (!target) {
        return false;
    }

    let opened = false;
    document.querySelectorAll('.fct-tabs').forEach((root) => {
        if (root.fctTabs && root.fctTabs.openTabHolding(target)) {
            opened = true;
        }
    });

    if (opened) {
        // In the title row layout, the tab itself or an element in its hidden title (the row shows the title
        // instead): scroll to its Tabs block, so the titles stay in view.
        const tab = target.closest('.fct-tab');
        const root = tab ? tab.parentElement.closest('.fct-tabs') : null;
        const nav = root ? root.querySelector(':scope > .fct-tabs__nav') : null;
        const toBlock = nav && nav.offsetParent !== null && (target === tab || target.getClientRects().length === 0);
        (toBlock ? root : target).scrollIntoView({block: 'start'});
    }

    return opened;
}

// A second click on a link to the same #id fires no hashchange, but its tab may be closed again.
function openFromSameLink(event) {
    // A click that opens a new tab or window, or that another script handled, is left to the browser.
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
    }
    const link = event.target.closest ? event.target.closest('a[href*="#"]') : null;
    if (link && link.hash && link.hash === window.location.hash && (!link.target || link.target === '_self')
        && link.origin === window.location.origin && link.pathname === window.location.pathname
        && link.search === window.location.search && openFromLink()) {
        event.preventDefault();
    }
}

function init() {
    document.querySelectorAll('.fct-tabs').forEach((root) => {
        if (!root.fctTabs) {
            root.fctTabs = new FluentCartTabs(root);
        }
    });
    // Again on load: the browser jumps to the #id itself then, over this scroll.
    if (openFromLink() && document.readyState !== 'complete') {
        window.addEventListener('load', openFromLink, {once: true});
    }
}

window.addEventListener('hashchange', openFromLink);
document.addEventListener('click', openFromSameLink);

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
} else {
    init();
}
