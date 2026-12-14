// The tab a key picks in this tab's own list (ARIA tabs pattern), or null for any other key.
export function tabForKey(event, tab) {
    const tabs = Array.from(tab.parentElement.querySelectorAll('[data-tab]'));
    const index = tabs.indexOf(tab);
    let key = event.key;

    // Left/right swap meaning on RTL pages.
    if (getComputedStyle(tab).direction === 'rtl' && (key === 'ArrowLeft' || key === 'ArrowRight')) {
        key = key === 'ArrowLeft' ? 'ArrowRight' : 'ArrowLeft';
    }

    const targets = {
        'Enter': index,
        ' ': index,
        'ArrowRight': (index + 1) % tabs.length,
        'ArrowLeft': (index - 1 + tabs.length) % tabs.length,
        'Home': 0,
        'End': tabs.length - 1,
    };
    if (!Object.prototype.hasOwnProperty.call(targets, key)) {
        return null;
    }

    event.preventDefault();
    return tabs[targets[key]];
}
