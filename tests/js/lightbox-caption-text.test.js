import {describe, expect, it} from 'vitest';
import Lightbox from '../../resources/public/single-product/lightbox/lightbox';

// XSS-01: a gallery title is text. The browser decodes "&lt;img ...&gt;" in the alt or the
// JSON attribute to real markup, so the caption must never parse it as HTML.
describe('lightbox caption', () => {
    it('shows the image title as text, not HTML', () => {
        const title = '<img src=x onerror=alert(1)>';
        const caption = {style: {}};
        const lb = new Lightbox({}, [{link: 'a.jpg', alt: title, title}]);
        lb.currentImageIndex = 0;
        lb.fadeIn = () => {};
        lb.outerContainer = {classList: {remove: () => {}}};
        lb.lightbox = {querySelector: (selector) => (selector === '.lb-caption' ? caption : {style: {}})};

        lb.updateDetails();

        expect(caption.innerHTML).toBeUndefined();
        expect(caption.textContent).toBe(title);
    });
});
