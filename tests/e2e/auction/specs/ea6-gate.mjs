// EA-6. The CI gate for the rendered pages: every page a buyer, a seller and an operator reaches, at 390, 768 and 1440 px in
// light and dark. axe (serious or critical fails), no horizontal overflow, no console error or failed request, then a keyboard walk
// (skip link first, every focus stop visible). It reuses the harness, so it boots its own app and database like the other specs.
import { runSpec, SIZES } from '../lib/harness.mjs';

const WIDTHS = [['390', SIZES.phone], ['768', { width: 768, height: 1024 }], ['1440', SIZES.desktop]];

export default () => runSpec('ea6', 'Accessibility, overflow, console and keyboard sweep', async (t) => {
    const lot = t.id_of('Set of four alloy wheels, 16-inch');
    const sale = t.sql(`select id from auction_settlements where winner_id=${t.user_id('sipho')} and status='awaiting_payment'`);
    const draft = t.sql(`select id from auctions where status='draft' and seller_id=${t.user_id('thandi')} limit 1`);
    const team = t.sql(`select current_team_id from users where id=${t.user_id('thandi')}`);

    const journeys = {
        sipho: [['home', '/dashboard'], ['browse', '/auctions'], ['browse-filtered', '/auctions?state=live&sort=price_desc&q=a'], ['lot', `/auctions/${lot}`], ['bids', '/bids'], ['watching', '/watchlist'], ['won', '/won'],
            ['notifications', '/notifications'], ['payments', '/settlements'], ['sale', `/settlements/${sale}`], ['profile', '/user/profile'], ['team-create', '/teams/create']],
        thandi: [['seller-lots', '/seller/auctions'], ['seller-drafts', '/seller/auctions?state=draft'], ['seller-create', '/seller/auctions/create'], ...(draft ? [['seller-edit', `/seller/auctions/${draft}/edit`]] : []), ['seller-payments', '/settlements'], ['team', `/teams/${team}`]],
        naledi: [['operator-home', '/dashboard'], ['operator-payments', '/operator/settlement-payments'], ['operator-payments-open', '/operator/settlement-payments?status=unmatched']],
    };

    for (const [who, pages] of Object.entries(journeys)) {
        const p = await t.person(who, { to: '/dashboard' });
        for (const [name, url] of pages) {
            const res = await p.go(url);
            t.check(`${who} ${name}: loads`, res && res.status() === 200, res && res.status());
            t.clean(p, `${who} ${name}`);
            for (const theme of ['light', 'dark']) {
                await p.page.emulateMedia({ colorScheme: theme });
                for (const [w, vp] of WIDTHS) {
                    await p.page.setViewportSize(vp);
                    await p.page.waitForTimeout(120);
                    await t.axe(p, `${who} ${name} ${w} ${theme}`);
                    if (w !== '1440') {
                        const ov = await p.page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
                        t.check(`no horizontal overflow: ${who} ${name} ${w} ${theme}`, ov <= 0, `overflow ${ov}px`);
                    }
                }
            }
            await p.page.emulateMedia({ colorScheme: 'light' });
            await p.page.setViewportSize(SIZES.desktop);
            await t.shot(p, `${who}-${name}-1440`, { full: false });
        }
    }

    // Keyboard walk on the pages people use most: the skip link comes first, every stop shows where focus is, nothing traps focus.
    const k = await t.person('sipho', { to: '/dashboard' });
    for (const [name, url] of [['browse', '/auctions'], ['lot', `/auctions/${lot}`], ['payments', '/settlements']]) {
        await k.go(url);
        await k.page.evaluate(() => { document.activeElement && document.activeElement.blur(); window.scrollTo(0, 0); });
        const stops = [];
        for (let i = 0; i < 30; i++) {
            await k.page.keyboard.press('Tab');
            stops.push(await k.page.evaluate(() => {
                const e = document.activeElement;
                if (!e || e === document.body) { return { body: true }; }
                const s = getComputedStyle(e);
                const r = e.getBoundingClientRect();
                const ring = (parseFloat(s.outlineWidth) > 0 && s.outlineStyle !== 'none') || (s.boxShadow && s.boxShadow !== 'none');
                return { tag: e.tagName.toLowerCase(), text: (e.innerText || e.getAttribute('aria-label') || e.getAttribute('href') || '').trim().slice(0, 40), ring, visible: r.width > 0 && r.height > 0, href: e.getAttribute('href') };
            }));
        }
        t.check(`keyboard ${name}: the skip link is the first stop`, stops[0] && /skip/i.test(stops[0].text || ''), JSON.stringify(stops[0]));
        const bad = stops.filter((s) => !s.body && (!s.ring || !s.visible));
        t.check(`keyboard ${name}: every focus stop is visible and shows a ring`, bad.length === 0, bad.map((s) => `${s.tag} "${s.text}"`).join(' | '));
        t.check(`keyboard ${name}: focus is not lost to the page body`, stops.filter((s) => s.body).length <= 1, stops.filter((s) => s.body).length);
        t.clean(k, `keyboard ${name}`);
    }
});
