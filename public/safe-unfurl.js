/*
 * Links in messages: addresses in the text become clickable, and the first address gets a preview card.
 * The message itself stays plain text. The server fetches the preview; the reader never contacts the linked page.
 * No dependencies.
 *
 *     SafeUnfurl.split('See https://example.org/a.')   // [{text: 'See '}, {url: 'https://example.org/a'}, {text: '.'}]
 *     SafeUnfurl.nodes(text)                            // the same as DOM nodes (text and <a>)
 *     SafeUnfurl.card(data)                             // the card from {url, title, description, siteName, image}
 *     SafeUnfurl.firstUrl(text)                         // the first address or null
 */
(function (root) {
    'use strict';

    /** Only http and https; "javascript:" and the like never become a link. */
    const URL_PATTERN = /https?:\/\/[^\s<>"'`]+/gi;
    /** Trailing punctuation is not part of the address; a closing bracket only if it does not balance an opening one inside the address. */
    const trimUrl = (url) => {
        let end = url;
        while (end.length > 0) {
            const last = end[end.length - 1];
            const closing = ')]}'.includes(last);
            if (/[.,;:!?'"»…>]/.test(last) || (closing && !balanced(end))) {
                end = end.slice(0, -1);
            } else {
                break;
            }
        }

        return end;
    };

    /** Are there at most as many closing as opening brackets? */
    const balanced = (text) => {
        const opens = (text.match(/[([{]/g) ?? []).length;
        const closes = (text.match(/[)\]}]/g) ?? []).length;

        return closes <= opens;
    };

    const split = (text) => {
        const parts = [];
        let last = 0;
        for (const match of text.matchAll(URL_PATTERN)) {
            const url = trimUrl(match[0]);
            if (!/^https?:\/\/[^/]/i.test(url)) {
                continue; // only "https://" without a host name
            }
            if (match.index > last) {
                parts.push({ text: text.slice(last, match.index) });
            }
            parts.push({ url });
            last = match.index + url.length;
        }
        if (last < text.length) {
            parts.push({ text: text.slice(last) });
        }

        return parts;
    };

    const firstUrl = (text) => split(text).find((part) => part.url !== undefined)?.url ?? null;

    /** An element with class and text. */
    const el = (tag, className, text) => {
        const element = document.createElement(tag);
        if (className) {
            element.className = className;
        }
        if (text !== undefined) {
            element.textContent = text;
        }

        return element;
    };

    /** A link to another site: opens in a new tab, passes on neither the opener nor the referrer, and is not followed by crawlers. */
    const external = (className, url, text) => {
        const link = el('a', className, text);
        link.href = url;
        link.target = '_blank';
        link.rel = 'noopener noreferrer nofollow';

        return link;
    };

    const nodes = (text) => split(text).map((part) => (part.url === undefined ? document.createTextNode(part.text) : external('unfurl-link', part.url, part.url)));

    const card = (data) => {
        const link = external('unfurl', data.url);
        if (data.image) {
            const image = el('img', 'unfurl__image');
            image.src = data.image;
            image.alt = '';
            image.loading = 'lazy';
            image.addEventListener('error', () => image.remove());
            link.append(image);
        }
        const body = el('span', 'unfurl__body');
        if (data.siteName) {
            body.append(el('span', 'unfurl__site', data.siteName));
        }
        body.append(el('span', 'unfurl__title', data.title));
        if (data.description) {
            body.append(el('span', 'unfurl__text', data.description));
        }
        link.append(body);

        return link;
    };

    root.SafeUnfurl = { split, firstUrl, nodes, card };
})(typeof window !== 'undefined' ? window : globalThis);
