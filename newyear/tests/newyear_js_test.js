'use strict';
/*
 * Проверки чистой логики assets/newyear.js без браузера (node, заглушки DOM и canvas):
 *   node newyear/tests/newyear_js_test.js
 * 1) план частиц plan(): бюджет ≤ 100 (десктоп) и ≤ 20 (мобильный) для всех стилей и размеров окна;
 * 2) дымовой прогон: для каждого стиля строятся частицы и рисуются кадры без исключений.
 * Это не тест интерфейса: реальный вид и поведение проверяются отдельно в браузере.
 */
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const file = path.join(__dirname, '../local/modules/efremoz.newyear/assets/newyear.js');
const code = fs.readFileSync(file, 'utf8');

let fails = 0, total = 0;
function check(name, ok, extra) {
    total++;
    if (!ok) { fails++; console.error('FAIL ' + name + (extra ? ': ' + extra : '')); }
}

function makeCtx(log) {
    const ctx = new Proxy({}, {
        get(t, k) {
            if (k in t) { return t[k]; }
            return function () {
                log.calls++;
                if (k === 'createRadialGradient' || k === 'createLinearGradient') { return { addColorStop() {} }; }
                return undefined;
            };
        },
        set(t, k, v) { t[k] = v; return true; },
        has() { return true; }
    });
    return ctx;
}

function makeEnv(opts) {
    const log = { calls: 0, frames: [], canvases: [] };
    const store = Object.assign({}, opts.storage || {});
    const els = [];
    function el(tag) {
        const e = {
            tag, style: { setProperty() {} }, children: [], listeners: {}, attrs: {}, hidden: false,
            classList: { _s: new Set(), add(c) { this._s.add(c); }, remove(c) { this._s.delete(c); }, toggle(c, f) { if (f === undefined ? !this._s.has(c) : f) { this._s.add(c); } else { this._s.delete(c); } }, contains(c) { return this._s.has(c); } },
            appendChild(c) { this.children.push(c); c.parentNode = this; return c; },
            removeChild(c) { this.children = this.children.filter(x => x !== c); c.parentNode = null; },
            setAttribute(k, v) { this.attrs[k] = v; },
            addEventListener(t, f) { (this.listeners[t] = this.listeners[t] || []).push(f); },
            contains(x) { return x === this || this.children.some(c => c.contains && c.contains(x)); },
            getBoundingClientRect() { return { top: 700, left: 300, width: 76, height: 38 }; },
            focus() {}, offsetWidth: 76, offsetHeight: 38,
            getContext() { const c = makeCtx(log); log.canvases.push(c); return c; }
        };
        els.push(e);
        return e;
    }
    const doc = {
        readyState: opts.late ? 'loading' : 'complete', hidden: false,
        documentElement: { clientWidth: opts.w, clientHeight: opts.h },
        body: null, listeners: {},
        createElement: el,
        addEventListener(t, f) { (this.listeners[t] = this.listeners[t] || []).push(f); },
        removeEventListener() {}
    };
    doc.body = el('body');
    let raf = null;
    const win = {
        EFREMOZ_NEWYEAR: opts.late ? undefined : (opts.cfg || {}),
        document: doc, innerWidth: opts.w, innerHeight: opts.h, devicePixelRatio: 1,
        localStorage: { getItem: k => (k in store ? store[k] : null), setItem: (k, v) => { store[k] = String(v); } },
        matchMedia: q => ({ matches: q.includes('reduce') ? !!opts.reduced : q.includes('coarse') ? !!opts.coarse : false, addEventListener() {} }),
        addEventListener() {}, setInterval() { return 1; }, setTimeout: (f, ms) => setTimeout(f, 0), clearTimeout,
        requestAnimationFrame(f) { raf = f; return 1; }, cancelAnimationFrame() {},
        visualViewport: null
    };
    win.self = win; win.top = win;
    win.window = win;
    const sandbox = Object.assign(win, { Math, Date, Object, Array, String, Number, Set, Proxy });
    vm.createContext(sandbox);
    vm.runInContext(code, sandbox, { filename: 'newyear.js' });
    return { fireLoaded: () => { (doc.listeners.DOMContentLoaded || []).forEach(f => f()); }, win, doc, store, log, frame: (ts) => { const f = raf; raf = null; if (f) { f(ts); } return !!f; }, els };
}

const styles = ['simple', 'crystals', 'fluffy', 'depth', 'sparkle', 'icy', 'festive'];

// 1) бюджет
{
    const env = makeEnv({ w: 1440, h: 900 });
    const API = env.win.EfremozNewyear;
    check('7 стилей', JSON.stringify(API.styles) === JSON.stringify(styles));
    const sum = a => a.reduce((x, y) => x + y, 0);
    const sizes = [[1440, 900], [1920, 1080], [2560, 1440], [3840, 2160], [1024, 768], [800, 600], [390, 844], [320, 568], [1260, 2000], [768, 1024], [200, 200]];
    for (const s of styles) {
        for (const [w, h] of sizes) {
            const d = sum(API.plan(s, w, h, false));
            const m = sum(API.plan(s, w, h, true));
            check(`desktop ≤100 ${s} ${w}x${h}`, d <= 100 && d >= 1, d);
            check(`mobile ≤20 ${s} ${w}x${h}`, m <= 20 && m >= 1, m);
        }
    }
    // эталонные числа на 1440×900 и 390×844 (README макетов; «С глубиной» урезан с 159 до 100 по бюджету)
    const exp = {
        simple: [[90], [6]], crystals: [[34], [6]], fluffy: [[26], [4]], depth: [[91, 9], [14, 2]],
        sparkle: [[20, 50], [3, 7]], icy: [[60], [8]], festive: [[40, 14, 12], [6, 2, 3]]
    };
    for (const s of styles) {
        check(`plan desktop ${s}`, JSON.stringify(API.plan(s, 1440, 900, false)) === JSON.stringify(exp[s][0]), JSON.stringify(API.plan(s, 1440, 900, false)));
        check(`plan mobile ${s}`, JSON.stringify(API.plan(s, 390, 844, true)) === JSON.stringify(exp[s][1]), JSON.stringify(API.plan(s, 390, 844, true)));
    }
}

// 2) дымовой прогон: рисование кадров всех стилей, десктоп и мобильный
for (const mobile of [false, true]) {
    for (const s of styles) {
        let err = null, env;
        try {
            env = makeEnv({
                w: mobile ? 390 : 1440, h: mobile ? 844 : 900, coarse: mobile,
                storage: { 'efremoz.newyear.style': s },
                cfg: { defaultStyle: 'icy', messages: {}, expiresAt: Date.now() + 3600e3 }
            });
            for (let i = 0; i < 40; i++) { env.frame(i * 16.7 + 1000); }
        } catch (e) { err = e; }
        check(`кадры ${s} ${mobile ? 'mobile' : 'desktop'}`, !err, err && err.stack);
        if (!err) {
            const st = env.win.EfremozNewyear.state();
            check(`state ${s} ${mobile ? 'mobile' : 'desktop'}`, st.snow && st.style === s && st.particles <= (mobile ? 20 : 100) && st.particles > 0 && st.button, JSON.stringify(st));
            check(`кадры нарисованы ${s}`, env.log.calls > 100, env.log.calls);
        }
    }
}

// 3) приоритет стиля и reduced-motion, истёкший период
{
    let env = makeEnv({ w: 1440, h: 900, cfg: { defaultStyle: 'festive' } });
    check('стиль по умолчанию из настроек', env.win.EfremozNewyear.state().style === 'festive');
    env = makeEnv({ w: 1440, h: 900, cfg: { defaultStyle: 'festive' }, storage: { 'efremoz.newyear.style': 'crystals' } });
    check('выбор сотрудника важнее', env.win.EfremozNewyear.state().style === 'crystals');
    env = makeEnv({ w: 1440, h: 900, cfg: { defaultStyle: 'festive' }, storage: { 'efremoz.newyear.style': 'bogus' } });
    check('мусор в localStorage → по умолчанию', env.win.EfremozNewyear.state().style === 'festive');
    env = makeEnv({ w: 1440, h: 900, cfg: { defaultStyle: 'bogus' } });
    check('мусор в настройках → simple', env.win.EfremozNewyear.state().style === 'simple');
    env = makeEnv({ w: 1440, h: 900, reduced: true });
    const rs = env.win.EfremozNewyear.state();
    check('reduced-motion: нет снега, гирлянды и кнопки', !rs.snow && !rs.garland && !rs.button && rs.particles === 0, JSON.stringify(rs));
    env = makeEnv({ w: 1440, h: 900, cfg: { expiresAt: Date.now() - 1000 } });
    const es = env.win.EfremozNewyear.state();
    check('период истёк: ничего не показывается', es.expired && !es.snow && !es.button, JSON.stringify(es));
    env = makeEnv({ w: 1440, h: 900, storage: { 'efremoz.newyear.enabled': '0' } });
    const off = env.win.EfremozNewyear.state();
    check('выключено кнопкой: кнопка есть, снега нет', off.button && !off.snow && !off.garland && !off.enabled, JSON.stringify(off));
}

// 3b) конфиг объявлен ниже скрипта (после его загрузки, до DOMContentLoaded): настройки всё равно применяются
{
    const env = makeEnv({ w: 1440, h: 900, late: true });
    env.win.EFREMOZ_NEWYEAR = { defaultStyle: 'icy', expiresAt: Date.now() + 3600e3, messages: { title: 'Тест' } };
    env.fireLoaded();
    const ls = env.win.EfremozNewyear.state();
    check('конфиг ниже скрипта: стиль по умолчанию и снег применены', ls.defaultStyle === 'icy' && ls.style === 'icy' && ls.snow, JSON.stringify(ls));
}

// 4) логика меню на заглушках: выбор стиля при выключенном снеге, Esc, клик вне меню, долгое нажатие
{
    const env = makeEnv({ w: 390, h: 844, coarse: true, storage: { 'efremoz.newyear.enabled': '0' } });
    const find = (pred) => env.els.find(pred);
    const arrow = find(e => e.attrs && e.attrs['aria-haspopup'] === 'menu');
    const toggle = find(e => e.tag === 'button' && e.textContent === '\u2744');
    const item = find(e => e.attrs && e.attrs['data-style'] === 'crystals');
    const menu = find(e => e.attrs && e.attrs.role === 'menu');
    const ev = (o) => Object.assign({ preventDefault() {}, stopPropagation() {}, detail: 1 }, o);
    const API = env.win.EfremozNewyear;
    check('меню изначально закрыто', menu.hidden === true && !API.state().menuOpen);
    check('снег выключен', !API.state().snow && !API.state().enabled);
    arrow.listeners.click[0](ev({}));
    check('стрелка открывает меню', menu.hidden === false && API.state().menuOpen);
    arrow.listeners.click[0](ev({}));
    check('повторный клик по стрелке закрывает', menu.hidden === true);
    arrow.listeners.click[0](ev({}));
    env.doc.listeners.keydown[0](ev({ key: 'Escape' }));
    check('Esc закрывает меню', menu.hidden === true && !API.state().menuOpen);
    arrow.listeners.click[0](ev({}));
    env.doc.listeners.pointerdown[0](ev({ target: env.doc.body }));
    check('клик вне меню закрывает', menu.hidden === true);
    arrow.listeners.click[0](ev({}));
    env.doc.listeners.pointerdown[0](ev({ target: item }));
    check('клик внутри меню не закрывает', menu.hidden === false);
    item.listeners.click[0](ev({}));
    const st = API.state();
    check('выбор стиля включает снег', st.enabled && st.snow && st.style === 'crystals', JSON.stringify(st));
    check('выбор сохранён в localStorage', env.store['efremoz.newyear.style'] === 'crystals' && env.store['efremoz.newyear.enabled'] === '1');
    check('меню закрыто после выбора', menu.hidden === true);
    check('частицы стиля «Кристаллы» на мобильном', st.groups.length === 1 && st.particles <= 20, JSON.stringify(st.groups));
    toggle.listeners.click[0](ev({}));
    check('клик по ❄ выключает снег', !API.state().enabled && !API.state().snow);
    toggle.listeners.click[0](ev({}));
    check('клик по ❄ включает снег', API.state().enabled && API.state().snow);
}
{
    const env = makeEnv({ w: 390, h: 844, coarse: true });
    const toggle = env.els.find(e => e.tag === 'button' && e.textContent === '\u2744');
    const ev = (o) => Object.assign({ preventDefault() {}, stopPropagation() {}, detail: 1 }, o);
    // долгое нажатие: таймер (в заглушке срабатывает сразу после текущего тика) открывает меню и гасит последующий click
    toggle.listeners.pointerdown[0](ev({ pointerType: 'touch', clientX: 5, clientY: 5 }));
    setTimeout(() => {
        const API = env.win.EfremozNewyear;
        check('долгое нажатие открывает меню', API.state().menuOpen);
        toggle.listeners.pointerup[0](ev({}));
        toggle.listeners.click[0](ev({}));
        check('click после долгого нажатия не переключает снег', API.state().enabled && API.state().menuOpen);
        console.log(fails === 0 ? `OK: ${total} проверок` : `ПРОВАЛЕНО: ${fails} из ${total}`);
        process.exit(fails === 0 ? 0 : 1);
    }, 20);
}
