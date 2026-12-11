/*
 * efremoz.newyear — «Новогоднее настроение»: снег шести стилей (один canvas, без WebGL), гирлянда вдоль верхней панели,
 * кнопка-снежинка (вкл/выкл всего сразу) и меню: переключатели «Снег» и «Гирлянда», выбор стиля. Без зависимостей. Только верхнее окно.
 *
 * Решение «показывать или нет» принимает сервер (активность модуля и период по часовому поясу портала):
 * этот файл вообще не подключается вне периода. В JS приходит window.EFREMOZ_NEWYEAR:
 *   defaultStyle — стиль по умолчанию из настроек модуля; expiresAt — момент конца периода (мс, UTC),
 *   чтобы открытая вкладка убрала эффекты вовремя; тексты интерфейса и лимиты частиц.
 *   defaultEnabled — «Снег у сотрудников по умолчанию» (true/false): состояние вкл/выкл для тех, у кого нет своего выбора.
 * Приоритет стиля: выбор сотрудника (localStorage) > defaultStyle > «Простой».
 * Удалённые в 1.1.1 стили «Пушистый» и «С глубиной» в localStorage или defaultStyle считаются невалидными → следующий по приоритету.
 * Приоритет вкл/выкл: выбор сотрудника (localStorage) > defaultEnabled > включено.
 *   defaultGarland — «Гирлянда у сотрудников по умолчанию» (true/false); showButton — «Показывать сотрудникам кнопку управления».
 * Снег и гирлянда (1.1.3) включаются независимо: снег — localStorage efremoz.newyear.enabled (старый ключ, прежние значения
 *   '1'/'0' действуют как раньше), гирлянда — efremoz.newyear.garland. Нет ключа гирлянды → прежний общий выбор enabled
 *   (миграция со старых версий, где ❄ выключала всё), иначе defaultGarland.
 * При showButton=false кнопки и меню нет в DOM, снег и гирлянда строго по настройкам администратора; личные значения
 *   в localStorage игнорируются и не изменяются.
 */
(function () {
    'use strict';

    // Только верхнее окно: в слайдере задач (iframe) эффекты не дублируем.
    try {
        if (window.self !== window.top) { return; }
    } catch (e) {
        return; // cross-origin iframe
    }
    if (window.__efremozNewyearLoaded) { return; }
    window.__efremozNewyearLoaded = true;

    // Настройки с сервера (window.EFREMOZ_NEWYEAR). Читаются при загрузке скрипта и повторно перед стартом (init):
    // если конфиг окажется ниже скрипта на странице, к моменту init он уже будет на месте.
    var cfg, STORAGE_KEY, STYLE_KEY, GARLAND_KEY, MOBILE_MAX_WIDTH, CAP_DESKTOP, CAP_MOBILE, EXPIRES_AT, MSG, DEFAULT_STYLE, DEFAULT_ENABLED;
    var DEFAULT_GARLAND, SHOW_BUTTON;
    var LONG_PRESS_MS = 500;
    var TAU = Math.PI * 2;

    var STYLE_IDS = ['simple', 'crystals', 'sparkle', 'icy', 'festive', 'balls'];
    var DEFAULT_NAMES = {
        simple: 'Простой', crystals: 'Кристаллы',
        sparkle: 'Блёстки', icy: 'Ледяной', festive: 'Праздничный', balls: 'Ёлочные шары'
    };
    function t(key, def) { return MSG[key] || def; }
    function styleName(id) { return (MSG.styles && MSG.styles[id]) || DEFAULT_NAMES[id]; }
    function validStyle(id) { return STYLE_IDS.indexOf(id) !== -1; }

    function configure() {
        cfg = window.EFREMOZ_NEWYEAR || {};
        STORAGE_KEY = cfg.storageKey || 'efremoz.newyear.enabled';
        STYLE_KEY = cfg.styleKey || 'efremoz.newyear.style';
        GARLAND_KEY = cfg.garlandKey || 'efremoz.newyear.garland';
        MOBILE_MAX_WIDTH = cfg.mobileMaxWidth || 767;
        // Бюджет частиц: жёсткий потолок независимо от настроек и размера окна.
        CAP_DESKTOP = Math.min(100, cfg.particlesDesktop || 100);
        CAP_MOBILE = Math.min(20, cfg.particlesMobile || 20);
        EXPIRES_AT = Number(cfg.expiresAt) || 0;
        MSG = cfg.messages || {};
        DEFAULT_STYLE = validStyle(cfg.defaultStyle) ? cfg.defaultStyle : 'simple';
        DEFAULT_ENABLED = parseEnabled(cfg.defaultEnabled, true);
        DEFAULT_GARLAND = parseEnabled(cfg.defaultGarland, true);
        SHOW_BUTTON = parseEnabled(cfg.showButton, true);
    }
    /** true/false, 'Y'/'N', 1/0, '1'/'0'; всё прочее (нет значения, мусор) → def. */
    function parseEnabled(v, def) {
        if (v === true || v === 'Y' || v === 1 || v === '1') { return true; }
        if (v === false || v === 'N' || v === 0 || v === '0') { return false; }
        return def;
    }
    configure();

    var mq = function (q) {
        return window.matchMedia ? window.matchMedia(q) : { matches: false, addEventListener: null, addListener: null };
    };
    var reducedMotion = mq('(prefers-reduced-motion: reduce)');
    var coarse = mq('(pointer: coarse)');

    function rnd(a, b) { return a + Math.random() * (b - a); }
    function pick(arr) { return arr[Math.floor(Math.random() * arr.length)]; }
    function sign() { return Math.random() < 0.5 ? -1 : 1; }
    function rad(deg) { return deg * Math.PI / 180; }
    function clamp(v, lo, hi) { return Math.min(hi, Math.max(lo, v)); }

    // ---------- хранилище ----------
    function readStored(key) {
        try { return window.localStorage.getItem(key); } catch (e) { return null; /* нет доступа к localStorage */ }
    }
    function writeStored(key, on) {
        try { window.localStorage.setItem(key, on ? '1' : '0'); } catch (e) { /* приватный режим */ }
    }
    /** Снег: кнопка скрыта → строго настройка администратора; иначе свой выбор ('1'/'0') > «Снег у сотрудников по умолчанию». */
    function readSnow() {
        if (!SHOW_BUTTON) { return DEFAULT_ENABLED; }
        return parseEnabled(readStored(STORAGE_KEY), DEFAULT_ENABLED);
    }
    /**
     * Гирлянда: кнопка скрыта → строго настройка администратора; иначе свой выбор в ключе гирлянды >
     * прежний общий выбор (старый enabled '1'/'0') > «Гирлянда у сотрудников по умолчанию».
     */
    function readGarland() {
        if (!SHOW_BUTTON) { return DEFAULT_GARLAND; }
        var g = readStored(GARLAND_KEY);
        if (g === '1' || g === '0') { return g === '1'; }
        return parseEnabled(readStored(STORAGE_KEY), DEFAULT_GARLAND);
    }
    function writeSnow(on) {
        // пока своего ключа гирлянды нет, она наследует общий enabled: перед записью снега фиксируем текущее
        // состояние гирлянды в её ключе, чтобы переключение снега не меняло гирлянду
        var g = readStored(GARLAND_KEY);
        if (g !== '1' && g !== '0') { writeGarland(readGarland()); }
        writeStored(STORAGE_KEY, on);
    }
    function writeGarland(on) { writeStored(GARLAND_KEY, on); }
    /** Совместимость: «эффекты включены» = включён снег. */
    function readEnabled() { return readSnow(); }
    function readStyle() {
        try {
            var v = window.localStorage.getItem(STYLE_KEY);
            if (v !== null && validStyle(v)) { return v; }
        } catch (e) { /* нет доступа к localStorage */ }
        return DEFAULT_STYLE;
    }
    function writeStyle(id) {
        try { window.localStorage.setItem(STYLE_KEY, id); } catch (e) { /* приватный режим */ }
    }

    function viewW() { return document.documentElement.clientWidth || window.innerWidth; }
    function viewH() { return document.documentElement.clientHeight || window.innerHeight; }
    function isMobile() { return viewW() <= MOBILE_MAX_WIDTH || !!coarse.matches; }

    // ---------- рисование частиц (одна функция на форму; всё в локальных координатах) ----------
    function crystalShape(ctx, R, lw, col, simple) {
        ctx.strokeStyle = col; ctx.lineWidth = lw; ctx.lineCap = 'round'; ctx.lineJoin = 'round';
        var br = simple ? [[0.55, 0.30]] : [[0.45, 0.30], [0.72, 0.20]];
        var k, a, i, s, bx, by, ex, ey;
        ctx.beginPath();
        for (k = 0; k < 6; k++) {
            a = k * TAU / 6;
            ex = Math.cos(a) * R; ey = Math.sin(a) * R;
            ctx.moveTo(0, 0); ctx.lineTo(ex, ey);
            for (i = 0; i < br.length; i++) {
                bx = Math.cos(a) * R * br[i][0]; by = Math.sin(a) * R * br[i][0];
                for (s = -1; s <= 1; s += 2) {
                    ctx.moveTo(bx, by);
                    ctx.lineTo(bx + Math.cos(a + s * Math.PI / 3) * R * br[i][1], by + Math.sin(a + s * Math.PI / 3) * R * br[i][1]);
                }
            }
        }
        ctx.stroke();
        if (!simple) { // шестиугольник в центре и точки на концах лучей
            ctx.beginPath();
            for (k = 0; k < 6; k++) {
                a = k * TAU / 6 + TAU / 12;
                if (k) { ctx.lineTo(Math.cos(a) * R * 0.17, Math.sin(a) * R * 0.17); } else { ctx.moveTo(Math.cos(a) * R * 0.17, Math.sin(a) * R * 0.17); }
            }
            ctx.closePath(); ctx.stroke();
            ctx.fillStyle = col;
            for (k = 0; k < 6; k++) {
                a = k * TAU / 6;
                ctx.beginPath(); ctx.arc(Math.cos(a) * R, Math.sin(a) * R, Math.max(0.8, lw * 0.55), 0, TAU); ctx.fill();
            }
        }
    }

    function rays(ctx, L, w) {
        ctx.beginPath();
        ctx.moveTo(0, -L); ctx.quadraticCurveTo(w, -w, L, 0); ctx.quadraticCurveTo(w, w, 0, L);
        ctx.quadraticCurveTo(-w, w, -L, 0); ctx.quadraticCurveTo(-w, -w, 0, -L);
        ctx.fill();
    }

    function star4Shape(ctx, L, col, bright, simple, alpha) {
        if (bright > 0.55 && !simple) { // свечение
            var g = ctx.createRadialGradient(0, 0, 0, 0, 0, L * 0.9);
            g.addColorStop(0, col + 'cc'); g.addColorStop(1, col + '00');
            ctx.globalAlpha = alpha * bright; ctx.fillStyle = g;
            ctx.beginPath(); ctx.arc(0, 0, L * 0.9, 0, TAU); ctx.fill();
            ctx.globalAlpha = alpha;
        }
        ctx.fillStyle = col;
        rays(ctx, L, L * 0.13);
        if (bright > 0.55 && !simple) { // малые диагональные лучи
            ctx.rotate(Math.PI / 4); rays(ctx, L * 0.5, L * 0.07); ctx.rotate(-Math.PI / 4);
        }
        ctx.fillStyle = '#fff';
        ctx.beginPath(); ctx.arc(0, 0, Math.max(0.8, L * 0.1), 0, TAU); ctx.fill();
    }

    function hexShape(ctx, r, ca, cb) {
        ctx.beginPath();
        for (var k = 0; k < 6; k++) {
            var a = k * TAU / 6;
            if (k) { ctx.lineTo(Math.cos(a) * r, Math.sin(a) * r); } else { ctx.moveTo(Math.cos(a) * r, Math.sin(a) * r); }
        }
        ctx.closePath();
        var g = ctx.createLinearGradient(-r, -r, r, r);
        g.addColorStop(0, ca); g.addColorStop(1, cb);
        ctx.fillStyle = g; ctx.fill();
        ctx.lineWidth = 1; ctx.strokeStyle = 'rgba(255,255,255,.8)'; ctx.stroke();
    }

    function beadShape(ctx, r, hi, lo) {
        var g = ctx.createRadialGradient(-r * 0.35, -r * 0.35, 0, 0, 0, r);
        g.addColorStop(0, '#ffffff'); g.addColorStop(0.35, hi); g.addColorStop(1, lo);
        ctx.fillStyle = g;
        ctx.beginPath(); ctx.arc(0, 0, r, 0, TAU); ctx.fill();
    }

    function asteriskShape(ctx, R, col) {
        ctx.strokeStyle = col; ctx.lineWidth = 1.3; ctx.lineCap = 'round';
        ctx.beginPath();
        for (var k = 0; k < 3; k++) {
            var ex = Math.cos(k * Math.PI / 3) * R, ey = Math.sin(k * Math.PI / 3) * R;
            ctx.moveTo(-ex, -ey); ctx.lineTo(ex, ey);
        }
        ctx.stroke();
    }

    function star5Shape(ctx, R, fill, hi) {
        ctx.beginPath();
        for (var k = 0; k < 10; k++) {
            var rr = k % 2 ? R * 0.46 : R, a = -Math.PI / 2 + k * Math.PI / 5;
            if (k) { ctx.lineTo(Math.cos(a) * rr, Math.sin(a) * rr); } else { ctx.moveTo(Math.cos(a) * rr, Math.sin(a) * rr); }
        }
        ctx.closePath();
        ctx.lineJoin = 'round'; ctx.lineWidth = R * 0.18; ctx.strokeStyle = fill; ctx.stroke();
        var g = ctx.createLinearGradient(0, -R, 0, R);
        g.addColorStop(0, hi); g.addColorStop(1, fill);
        ctx.fillStyle = g; ctx.fill();
    }

    function treeShape(ctx, H, simple) {
        var w = H * 0.62, i;
        ctx.fillStyle = '#8B5A2B'; ctx.fillRect(-H * 0.06, H * 0.38, H * 0.12, H * 0.12);
        var tiers = [[-H * 0.5, 0, w * 0.55], [-H * 0.28, H * 0.22, w * 0.8], [-H * 0.06, H * 0.44, w]];
        var g = ctx.createLinearGradient(-w / 2, 0, w / 2, 0);
        g.addColorStop(0, '#1E8A4C'); g.addColorStop(1, '#52C97F');
        ctx.fillStyle = g; ctx.lineJoin = 'round'; ctx.strokeStyle = '#176f3d'; ctx.lineWidth = 0.8;
        for (i = 0; i < tiers.length; i++) {
            ctx.beginPath(); ctx.moveTo(0, tiers[i][0]); ctx.lineTo(tiers[i][2] / 2, tiers[i][1]); ctx.lineTo(-tiers[i][2] / 2, tiers[i][1]);
            ctx.closePath(); ctx.fill(); ctx.stroke();
        }
        if (!simple) { // снег на ветвях и игрушки
            ctx.fillStyle = 'rgba(255,255,255,.9)';
            for (i = 0; i < tiers.length; i++) {
                var top = tiers[i][0], bot = tiers[i][1], ww = tiers[i][2];
                ctx.beginPath(); ctx.moveTo(0, top); ctx.lineTo(ww * 0.2, top + (bot - top) * 0.38); ctx.lineTo(-ww * 0.2, top + (bot - top) * 0.38);
                ctx.closePath(); ctx.fill();
            }
            if (H >= 22) {
                var cols = ['#FF6B6B', '#FFD66B', '#6BC8FF'], pos = [[-0.12, 0.16], [0.14, 0.3], [-0.2, 0.4]];
                for (i = 0; i < 3; i++) {
                    ctx.fillStyle = cols[i];
                    ctx.beginPath(); ctx.arc(pos[i][0] * w * 1.2, pos[i][1] * H, H * 0.035, 0, TAU); ctx.fill();
                }
            }
        }
        ctx.save(); ctx.translate(0, -H * 0.52); star5Shape(ctx, H * 0.13, '#FFD66B', '#FFF3B0'); ctx.restore();
    }

    /**
     * Ёлочный шар: блестящая сфера с бликом и маленьким колпачком с петелькой сверху.
     * pal = { hi, mid, lo } — светлый блик, основной цвет, тень.
     */
    var BALL_COLORS = [
        { hi: '#FF8A80', mid: '#E53935', lo: '#8E1512' }, // красный
        { hi: '#FFE9A0', mid: '#F2C230', lo: '#A87C08' }, // золотой
        { hi: '#9CCBFF', mid: '#2F7FE0', lo: '#123F8C' }, // синий
        { hi: '#9BE8B0', mid: '#2FAE57', lo: '#13632E' }, // зелёный
        { hi: '#FFFFFF', mid: '#C9D2DC', lo: '#7C8794' }  // серебро
    ];
    function ballShape(ctx, R, pal) {
        var cy = R * 0.12, r = R * 0.84; // сфера чуть ниже центра, сверху место под колпачок
        // колпачок
        var capW = R * 0.42, capTop = cy - r - R * 0.16, capH = R * 0.24;
        var cg = ctx.createLinearGradient(-capW / 2, 0, capW / 2, 0);
        cg.addColorStop(0, '#B8922E'); cg.addColorStop(0.5, '#FFE08A'); cg.addColorStop(1, '#A37F1F');
        ctx.fillStyle = cg;
        ctx.fillRect(-capW / 2, capTop, capW, capH);
        // петелька
        ctx.strokeStyle = '#E8C766'; ctx.lineWidth = Math.max(0.8, R * 0.07);
        ctx.beginPath(); ctx.arc(0, capTop - R * 0.07, R * 0.1, 0, TAU); ctx.stroke();
        // сфера
        var g = ctx.createRadialGradient(-r * 0.38, cy - r * 0.4, r * 0.05, 0, cy, r * 1.05);
        g.addColorStop(0, pal.hi); g.addColorStop(0.35, pal.mid); g.addColorStop(1, pal.lo);
        ctx.fillStyle = g;
        ctx.beginPath(); ctx.arc(0, cy, r, 0, TAU); ctx.fill();
        // блик
        ctx.save();
        ctx.translate(-r * 0.36, cy - r * 0.4); ctx.rotate(-0.6);
        ctx.fillStyle = 'rgba(255,255,255,.8)';
        ctx.beginPath(); ctx.ellipse(0, 0, r * 0.14, r * 0.26, 0, 0, TAU); ctx.fill();
        ctx.restore();
    }

    /** Рисует одну частицу в позиции (p.x, p.y). alpha — итоговая прозрачность (с мерцанием). */
    function drawParticle(ctx, p, alpha) {
        ctx.save();
        ctx.translate(p.x, p.y);
        if (p.rot) { ctx.rotate(p.rot); }
        ctx.globalAlpha = alpha;
        switch (p.k) {
            case 'dot':
                ctx.fillStyle = p.col || '#ffffff';
                ctx.beginPath(); ctx.arc(0, 0, p.s, 0, TAU); ctx.fill();
                break;
            case 'crystal': crystalShape(ctx, p.s, p.lw, p.col || '#ffffff', p.simple); break;
            case 'star4': star4Shape(ctx, p.s, p.col, p.bright, p.simple, alpha); break;
            case 'hex': hexShape(ctx, p.s, p.ca, p.cb); break;
            case 'bead': beadShape(ctx, p.s, p.ca, p.cb); break;
            case 'ast': asteriskShape(ctx, p.s, p.col); break;
            case 'star5': star5Shape(ctx, p.s, p.ca, p.cb); break;
            case 'tree': treeShape(ctx, p.s, p.simple); break;
            case 'ball': ballShape(ctx, p.s, p.pal); break;
        }
        ctx.restore();
    }

    // ---------- стили: группы частиц ----------
    // d / m — число частиц группы на 1440×900 (десктоп) и на 390×844 (мобильный); make(m) создаёт частицу.
    // sp — скорость вниз px/с, dr и amp — снос и амплитуда покачивания px/с, vr — вращение рад/с,
    // al — прозрачность, ext — размер для зацикливания у краёв.
    function base(o) {
        o.ph = rnd(0, TAU);
        return o;
    }

    var STYLES = {
        // «Простой»: белые круглые точки (как в версии 1.0)
        simple: [
            {
                d: 90, m: 6, min: 4, make: function () {
                    var dk = 0.4 + Math.random() * 0.6;
                    return base({ k: 'dot', s: 1.2 + dk * 2.8, ext: 6, al: 0.45 + dk * 0.5, sp: 18 + dk * 42, dr: rnd(-9, 9), amp: 10 });
                }
            }
        ],
        crystals: [
            {
                d: 34, m: 6, make: function (m) {
                    var R = m ? rnd(7, 12) : rnd(9, 19);
                    return base({
                        k: 'crystal', s: R, ext: R * 1.2, lw: R > 12 ? 1.9 : 1.5, col: pick(['#ffffff', '#ffffff', '#E6F2FF']), simple: m,
                        al: rnd(0.75, 1), sp: rnd(22, 55), dr: rnd(-8, 8), amp: 8, rot: rnd(0, TAU), vr: sign() * rad(rnd(12, 45))
                    });
                }
            }
        ],
        sparkle: [
            { // яркие звёздочки (со свечением и малыми лучами на десктопе)
                d: 20, m: 3, make: function (m) {
                    var L = m ? rnd(6, 10) : rnd(9, 16);
                    return base({
                        k: 'star4', s: L, ext: L * 1.2, col: pick(['#FFFFFF', '#FFF1C2', '#CDEBFF', '#FFFFFF']), bright: rnd(0.8, 1), simple: m,
                        al: rnd(0.9, 1), tw: rnd(0.8, 2.5), tt: rnd(0, 3), sp: rnd(10, 30), dr: rnd(-5, 5), amp: 4
                    });
                }
            },
            { // тусклые звёздочки и точки
                d: 50, m: 7, make: function () {
                    var col = pick(['#FFFFFF', '#FFF1C2', '#CDEBFF', '#FFFFFF']);
                    if (Math.random() < 0.45) {
                        return base({ k: 'star4', s: rnd(3.5, 6), ext: 8, col: col, bright: 0.3, simple: true, al: rnd(0.45, 0.7), tw: rnd(0.8, 2.5), tt: rnd(0, 3), sp: rnd(10, 30), dr: rnd(-5, 5), amp: 4 });
                    }
                    return base({ k: 'dot', s: rnd(0.8, 1.6), ext: 4, col: col, al: rnd(0.25, 0.5), tw: rnd(0.8, 2.5), tt: rnd(0, 3), sp: rnd(10, 30), dr: rnd(-5, 5), amp: 4 });
                }
            }
        ],
        icy: [
            {
                d: 60, m: 8, make: function (m) {
                    var k = Math.random(), sp = rnd(18, 50), dr = rnd(-8, 8);
                    if (k < 0.4) {
                        var rb = m ? rnd(4, 9) : rnd(3, 11);
                        return base({ k: 'bead', s: rb, ext: rb + 2, ca: pick(['#BFE6FF', '#DDE5EE', '#9ED8F5']), cb: pick(['#4AA3F0', '#7CC4FF', '#AEB9C6']), al: rnd(0.7, 0.95), sp: sp, dr: dr, amp: 6 });
                    }
                    if (k < 0.72) {
                        var rh = m ? rnd(4, 9) : rnd(4, 10);
                        return base({ k: 'hex', s: rh, ext: rh + 2, rot: rnd(0, TAU), vr: sign() * rad(rnd(6, 20)), ca: '#EEF4FA', cb: pick(['#8FCBFF', '#AEB9C6', '#6DB6F5']), al: rnd(0.7, 0.95), sp: sp, dr: dr, amp: 6 });
                    }
                    var ra = m ? rnd(4, 9) : rnd(4, 11);
                    return base({ k: 'ast', s: ra, ext: ra + 2, rot: rnd(0, TAU), col: pick(['#DDE5EE', '#BFE6FF', '#9ED8F5']), al: rnd(0.75, 0.95), sp: sp, dr: dr, amp: 6 });
                }
            }
        ],
        festive: [
            { // белые точки
                d: 40, m: 6, make: function () {
                    return base({ k: 'dot', s: rnd(1.5, 3), ext: 5, al: rnd(0.5, 0.9), sp: rnd(20, 50), dr: rnd(-8, 8), amp: 8 });
                }
            },
            { // звёзды
                d: 14, m: 2, make: function () {
                    return base({ k: 'star5', s: rnd(7, 12), ext: 14, rot: rnd(0, TAU), vr: sign() * rad(rnd(10, 30)), ca: pick(['#FFD66B', '#FFD66B', '#FFE9A8']), cb: '#FFF6CC', al: rnd(0.85, 1), sp: rnd(20, 50), dr: rnd(-8, 8), amp: 6 });
                }
            },
            { // ёлочки: качаются ±15°, на мобильном без игрушек и снега на ветвях
                d: 12, m: 3, make: function (m) {
                    var H = m ? rnd(22, 30) : rnd(28, 42);
                    return base({ k: 'tree', s: H, ext: H * 0.7, simple: m, sway: rad(rnd(6, 15)), al: rnd(0.88, 1), sp: rnd(20, 50), dr: rnd(-8, 8), amp: 6 });
                }
            }
        ],
        balls: [
            { // ёлочные шары: медленно падают и слегка покачиваются (маятник ±6–12°)
                d: 14, m: 4, min: 2, make: function (m) {
                    var D = m ? rnd(10, 18) : rnd(14, 28);
                    return base({
                        k: 'ball', s: D / 2, ext: D * 0.6, pal: pick(BALL_COLORS), sway: rad(rnd(6, 12)),
                        al: rnd(0.9, 1), sp: rnd(12, 24), dr: rnd(-3, 3), amp: 5
                    });
                }
            },
            { // мелкий простой снег
                d: 40, m: 6, make: function () {
                    return base({ k: 'dot', s: rnd(1, 2.2), ext: 4, al: rnd(0.45, 0.85), sp: rnd(18, 45), dr: rnd(-8, 8), amp: 8 });
                }
            }
        ]
    };

    /**
     * Сколько частиц в каждой группе стиля для окна w×h. Чистая функция.
     * Плотность масштабируется по площади (десктоп от 1440×900, мобильный от 390×844); сумма не больше бюджета
     * (100 на десктопе, 20 на мобильном).
     */
    function plan(styleId, w, h, mob) {
        var groups = STYLES[styleId] || STYLES.simple;
        var area = w * h;
        var scale = mob ? clamp(area / (390 * 844), 0.5, 2) : clamp(area / (1440 * 900), 0.25, 1.6);
        var cap = mob ? CAP_MOBILE : CAP_DESKTOP;
        var n = [], total = 0, i;
        for (i = 0; i < groups.length; i++) {
            n.push(Math.max(groups[i].min || 1, Math.round((mob ? groups[i].m : groups[i].d) * scale)));
            total += n[i];
        }
        if (total > cap) {
            var f = cap / total;
            total = 0;
            for (i = 0; i < n.length; i++) { n[i] = Math.max(1, Math.floor(n[i] * f)); total += n[i]; }
            while (total > cap) { // подстраховка, если минимумы групп не дали уложиться
                var mi = 0;
                for (i = 1; i < n.length; i++) { if (n[i] > n[mi]) { mi = i; } }
                if (n[mi] <= 1) { break; }
                n[mi]--; total--;
            }
        }
        return n;
    }

    // ---------- снег ----------
    var snow = {
        canvas: null, ctx: null, groups: [], raf: 0, last: 0, running: false, w: 0, h: 0, dpr: 1, mob: false, style: 'simple'
    };

    function spawn(gi, x, y) {
        var p = STYLES[snow.style][gi].make(snow.mob);
        p.x = x; p.y = y;
        if (p.tw) { p.tt = p.tt || 0; }
        return p;
    }

    function shuffled(n) {
        var a = [], i, j, tmp;
        for (i = 0; i < n; i++) { a.push(i); }
        for (i = n - 1; i > 0; i--) { j = Math.floor(Math.random() * (i + 1)); tmp = a[i]; a[i] = a[j]; a[j] = tmp; }
        return a;
    }

    /** Подгоняет число частиц каждой группы под plan(). Первое заполнение — равномерное, без куч. */
    function syncParticles() {
        var counts = plan(snow.style, snow.w, snow.h, snow.mob);
        for (var gi = 0; gi < counts.length; gi++) {
            var arr = snow.groups[gi] || (snow.groups[gi] = []);
            var n = counts[gi];
            if (arr.length > n) { arr.length = n; }
            if (arr.length === 0 && n > 0) {
                var xs = shuffled(n), ys = shuffled(n);
                for (var i = 0; i < n; i++) {
                    arr.push(spawn(gi, (xs[i] + Math.random()) / n * snow.w, (ys[i] + Math.random()) / n * snow.h));
                }
            }
            while (arr.length < n) { arr.push(spawn(gi, Math.random() * snow.w, Math.random() * snow.h)); }
        }
        snow.groups.length = counts.length;
    }

    function rebuildParticles() {
        snow.groups = [];
        syncParticles();
    }

    function countParticles() {
        var c = 0;
        for (var i = 0; i < snow.groups.length; i++) { c += snow.groups[i].length; }
        return c;
    }

    function resizeSnow() {
        if (!snow.canvas) { return; }
        snow.dpr = Math.min(window.devicePixelRatio || 1, 2);
        snow.w = viewW();
        snow.h = viewH();
        snow.canvas.width = Math.round(snow.w * snow.dpr);
        snow.canvas.height = Math.round(snow.h * snow.dpr);
        snow.ctx.setTransform(snow.dpr, 0, 0, snow.dpr, 0, 0);
        var mob = isMobile();
        snow.canvas.style.opacity = mob ? '0.65' : '0.75'; // как у .75 / .65 в макетах
        if (mob !== snow.mob) {
            snow.mob = mob;
            rebuildParticles();
        } else {
            syncParticles();
        }
    }

    function drawSnow(ts) {
        if (!snow.running) { return; }
        var dt = snow.last ? Math.min((ts - snow.last) / 1000, 0.1) : 0;
        snow.last = ts;
        var ctx = snow.ctx, w = snow.w, h = snow.h;
        ctx.clearRect(0, 0, w, h);
        // мягкая тень: на тёмном фоне не видна, на белых карточках не даёт частицам пропасть (на мобильном без неё)
        ctx.shadowColor = 'rgba(22,66,140,.55)';
        ctx.shadowBlur = snow.mob ? 0 : 3;
        for (var gi = 0; gi < snow.groups.length; gi++) {
            var arr = snow.groups[gi];
            for (var i = 0; i < arr.length; i++) {
                var p = arr[i];
                p.y += p.sp * dt;
                p.ph += dt * 0.8;
                p.x += (p.dr + Math.sin(p.ph) * p.amp) * dt;
                if (p.vr) { p.rot += p.vr * dt; }
                if (p.sway) { p.rot = Math.sin(p.ph) * p.sway; }
                if (p.y - p.ext > h) { // у нижнего края частица возвращается наверх (новая, того же слоя)
                    p = arr[i] = spawn(gi, Math.random() * w, 0);
                    p.y = -p.ext;
                }
                if (p.x < -p.ext - 10) { p.x = w + p.ext + 10; } else if (p.x > w + p.ext + 10) { p.x = -p.ext - 10; }
                var a = p.al;
                if (p.tw) { // мерцание 0.15 ↔ 1.0
                    p.tt += dt;
                    a = p.al * (0.15 + 0.85 * (0.5 + 0.5 * Math.sin(TAU * p.tt / p.tw + p.ph)));
                }
                ctx.shadowBlur = snow.mob ? 0 : 3;
                drawParticle(ctx, p, a);
            }
        }
        ctx.globalAlpha = 1;
        snow.raf = window.requestAnimationFrame(drawSnow);
    }

    function startSnow() {
        if (!snow.canvas) {
            snow.canvas = document.createElement('canvas');
            snow.canvas.id = 'efremoz-newyear-snow';
            snow.canvas.setAttribute('aria-hidden', 'true');
            document.body.appendChild(snow.canvas);
            snow.ctx = snow.canvas.getContext('2d');
            snow.style = readStyle();
            snow.mob = isMobile();
            snow.groups = [];
            resizeSnow();
        }
        if (!snow.running && !document.hidden) {
            snow.running = true;
            snow.last = 0;
            snow.raf = window.requestAnimationFrame(drawSnow);
        }
    }

    function pauseSnow() {
        snow.running = false;
        if (snow.raf) { window.cancelAnimationFrame(snow.raf); snow.raf = 0; }
    }

    function removeSnow() {
        pauseSnow();
        if (snow.canvas && snow.canvas.parentNode) { snow.canvas.parentNode.removeChild(snow.canvas); }
        snow.canvas = null; snow.ctx = null; snow.groups = [];
    }

    /** Применить выбранный стиль к уже идущему снегу. */
    function restyleSnow() {
        if (!snow.canvas) { return; }
        snow.style = readStyle();
        rebuildParticles();
    }

    // ---------- гирлянда ----------
    var garland = null;
    var GARLAND_COLORS = ['#ff4d4d', '#ffd34d', '#4dff88', '#4dc3ff', '#ff7be0', '#ff9f43'];

    function buildGarland() {
        if (garland) { return; }
        garland = document.createElement('div');
        garland.id = 'efremoz-newyear-garland';
        garland.setAttribute('aria-hidden', 'true');
        var wire = document.createElement('div');
        wire.className = 'eny-wire';
        garland.appendChild(wire);
        // лампочки на проводе: шаг 30px, провод y = 2 + 22*(1 - ((x-60)/60)^2) в пределах сегмента 120px
        var width = Math.max(viewW(), 320);
        for (var x = 15, i = 0; x < width + 30; x += 30, i++) {
            var seg = ((x % 120) + 120) % 120;
            var tt = (seg - 60) / 60;
            var y = 2 + 22 * (1 - tt * tt);
            var b = document.createElement('span');
            b.className = 'eny-bulb';
            b.style.left = x + 'px';
            b.style.top = (y + 1) + 'px';
            b.style.setProperty('--eny-color', GARLAND_COLORS[i % GARLAND_COLORS.length]);
            b.style.setProperty('--eny-delay', (-(i % 4) * 0.4) + 's');
            garland.appendChild(b);
        }
        document.body.appendChild(garland);
    }

    function removeGarland() {
        if (garland && garland.parentNode) { garland.parentNode.removeChild(garland); }
        garland = null;
    }

    // ---------- кнопка ❄, капсула со стрелкой и меню ----------
    var ui = null, button = null, arrow = null, menu = null, items = {};
    var switches = {}; // переключатели меню: snow, garland
    var menuOpen = false;
    var longFired = false, pressTimer = 0, pressX = 0, pressY = 0;

    var SVG_CHEVRON = '<svg viewBox="0 0 12 8" width="12" height="8" aria-hidden="true"><path d="M1.5 6.5 6 2l4.5 4.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    var SVG_CHECK = '<svg viewBox="0 0 18 18" width="18" height="18" aria-hidden="true"><circle cx="9" cy="9" r="9" fill="#2f7fc1"/><path d="M5 9.3 7.7 12 13 6.4" fill="none" stroke="#fff" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>';

    /** Мини-превью стиля в плитке 32×32 (те же функции рисования, что у снега). */
    function drawPreview(canvas, id) {
        var dpr = 2;
        canvas.width = 32 * dpr; canvas.height = 32 * dpr;
        var c = canvas.getContext('2d');
        if (!c) { return; }
        c.setTransform(dpr, 0, 0, dpr, 0, 0);
        var g = c.createLinearGradient(0, 0, 32, 32);
        g.addColorStop(0, '#2a67c9'); g.addColorStop(1, '#10357a');
        c.fillStyle = g;
        c.fillRect(0, 0, 32, 32);
        var P = function (o) { o.x = o.x || 16; o.y = o.y || 16; drawParticle(c, o, o.al === undefined ? 1 : o.al); };
        switch (id) {
            case 'simple':
                P({ k: 'dot', s: 4.2, x: 13, y: 15 }); P({ k: 'dot', s: 2.4, x: 23, y: 9, al: 0.8 }); P({ k: 'dot', s: 2, x: 21, y: 23, al: 0.7 });
                break;
            case 'crystals': P({ k: 'crystal', s: 12, lw: 1.5, col: '#ffffff' }); break;
            case 'sparkle': P({ k: 'star4', s: 11, col: '#FFF1C2', bright: 1, al: 1 }); break;
            case 'icy': P({ k: 'bead', s: 10, ca: '#BFE6FF', cb: '#4AA3F0', al: 0.95 }); P({ k: 'ast', s: 5, col: '#DDE5EE', x: 24, y: 24 }); break;
            case 'festive': P({ k: 'tree', s: 24, y: 17, al: 1 }); break;
            case 'balls':
                P({ k: 'ball', s: 11, x: 13, y: 16, pal: BALL_COLORS[0] });
                P({ k: 'ball', s: 6.5, x: 24, y: 22, pal: BALL_COLORS[1] });
                P({ k: 'dot', s: 1.4, x: 24, y: 8, al: 0.8 });
                break;
        }
    }

    function buildMenu() {
        menu = document.createElement('div');
        menu.id = 'efremoz-newyear-menu';
        menu.setAttribute('role', 'menu');
        menu.setAttribute('aria-label', t('title', 'Стиль снега'));
        menu.hidden = true;
        var title = document.createElement('div');
        title.className = 'eny-menu-title';
        title.textContent = t('title', 'Стиль снега');
        menu.appendChild(title);
        // 1.1.3: два независимых переключателя «Снег» и «Гирлянда»
        menu.appendChild(buildSwitch('snow', t('snow', 'Снег')));
        menu.appendChild(buildSwitch('garland', t('garland', 'Гирлянда')));
        var sep = document.createElement('div');
        sep.className = 'eny-menu-sep';
        sep.setAttribute('role', 'separator');
        menu.appendChild(sep);
        for (var i = 0; i < STYLE_IDS.length; i++) {
            (function (id) {
                var it = document.createElement('button');
                it.type = 'button';
                it.className = 'eny-item';
                it.setAttribute('role', 'menuitemradio');
                it.setAttribute('data-style', id);
                var prev = document.createElement('canvas');
                prev.className = 'eny-prev';
                prev.setAttribute('aria-hidden', 'true');
                var name = document.createElement('span');
                name.className = 'eny-name';
                var b = document.createElement('b');
                b.textContent = styleName(id);
                name.appendChild(b);
                if (id === DEFAULT_STYLE) {
                    var sub = document.createElement('i');
                    sub.textContent = t('default', 'по умолчанию');
                    name.appendChild(sub);
                }
                var chk = document.createElement('span');
                chk.className = 'eny-check';
                chk.innerHTML = SVG_CHECK;
                it.appendChild(prev); it.appendChild(name); it.appendChild(chk);
                it.addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    selectStyle(id);
                });
                menu.appendChild(it);
                items[id] = it;
                drawPreview(prev, id);
            })(STYLE_IDS[i]);
        }
        var hint = document.createElement('div');
        hint.className = 'eny-menu-hint';
        hint.textContent = t('hint', 'Клик по \u2744 \u2014 вкл/выкл снега. Ваш выбор сохраняется.');
        menu.appendChild(hint);
        menu.addEventListener('keydown', onMenuKey);
        return menu;
    }

    /** Переключатель в меню: button role=menuitemcheckbox, работает мышью, тачем, Enter и Space. */
    function buildSwitch(kind, label) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'eny-switch';
        b.id = 'efremoz-newyear-switch-' + kind;
        b.setAttribute('role', 'menuitemcheckbox');
        b.setAttribute('data-switch', kind);
        var name = document.createElement('span');
        name.className = 'eny-switch-name';
        name.textContent = label;
        var track = document.createElement('span');
        track.className = 'eny-switch-track';
        track.setAttribute('aria-hidden', 'true');
        var knob = document.createElement('span');
        knob.className = 'eny-switch-knob';
        track.appendChild(knob);
        b.appendChild(name); b.appendChild(track);
        b.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (kind === 'snow') { writeSnow(!readSnow()); } else { writeGarland(!readGarland()); }
            apply();
            b.focus();
        });
        switches[kind] = b;
        return b;
    }

    function buildUi() {
        if (ui) { return; }
        if (!SHOW_BUTTON) { return; } // «Показывать сотрудникам кнопку управления» = Нет: кнопки и меню нет в DOM
        ui = document.createElement('div');
        ui.id = 'efremoz-newyear-ui';

        arrow = document.createElement('button');
        arrow.type = 'button';
        arrow.id = 'efremoz-newyear-arrow';
        arrow.setAttribute('aria-haspopup', 'menu');
        arrow.setAttribute('aria-expanded', 'false');
        arrow.setAttribute('aria-controls', 'efremoz-newyear-menu');
        arrow.setAttribute('aria-label', t('menu', 'Выбрать стиль снега'));
        arrow.innerHTML = SVG_CHEVRON;
        arrow.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (menuOpen) { closeMenu(); } else { openMenu(e.detail === 0); }
        });

        button = document.createElement('button');
        button.type = 'button';
        button.id = 'efremoz-newyear-toggle';
        button.textContent = '\u2744';
        button.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (longFired) { longFired = false; return; } // клик после долгого нажатия, меню уже открыто
            closeMenu();
            // ❄ включает или выключает всё сразу: если хоть что-то включено — выключить оба, иначе включить оба
            var all = !(readSnow() || readGarland());
            writeSnow(all);
            writeGarland(all);
            apply();
        });
        button.addEventListener('pointerdown', onPressStart);
        button.addEventListener('pointermove', onPressMove);
        button.addEventListener('pointerup', onPressEnd);
        button.addEventListener('pointercancel', onPressEnd);
        button.addEventListener('pointerleave', onPressEnd);
        button.addEventListener('contextmenu', function (e) { e.preventDefault(); }); // долгое нажатие на тач-экране

        var tip = document.createElement('div');
        tip.className = 'eny-tip';
        tip.setAttribute('aria-hidden', 'true');
        tip.textContent = t('tip', 'Клик \u2014 вкл/выкл, стрелка \u2014 стиль');

        ui.appendChild(buildMenu());
        ui.appendChild(tip);
        ui.appendChild(arrow);
        ui.appendChild(button);
        document.body.appendChild(ui);
        document.addEventListener('pointerdown', onOutside, true);
        document.addEventListener('keydown', onEsc, true);
    }

    function removeUi() {
        closeMenu();
        clearPress();
        document.removeEventListener('pointerdown', onOutside, true);
        document.removeEventListener('keydown', onEsc, true);
        if (ui && ui.parentNode) { ui.parentNode.removeChild(ui); }
        ui = null; button = null; arrow = null; menu = null; items = {}; switches = {};
    }

    // Долгое нажатие на ❄ (≈ 500 мс) на тач-устройствах открывает меню.
    function onPressStart(e) {
        if (e.pointerType === 'mouse') { return; }
        clearPress();
        longFired = false;
        pressX = e.clientX; pressY = e.clientY;
        pressTimer = window.setTimeout(function () {
            pressTimer = 0;
            longFired = true;
            openMenu(false);
        }, LONG_PRESS_MS);
    }
    function onPressMove(e) {
        if (pressTimer && (Math.abs(e.clientX - pressX) > 10 || Math.abs(e.clientY - pressY) > 10)) { clearPress(); }
    }
    function onPressEnd() {
        clearPress();
        if (longFired) { // если click не придёт (pointercancel), флаг не должен «залипнуть»
            window.setTimeout(function () { longFired = false; }, 600);
        }
    }
    function clearPress() {
        if (pressTimer) { window.clearTimeout(pressTimer); pressTimer = 0; }
    }

    function openMenu(focusItem) {
        if (!menu || menuOpen) { return; }
        var vv = window.visualViewport;
        var rect = ui.getBoundingClientRect();
        var avail = rect.top - 18;
        if (vv && vv.height) { avail = Math.min(avail, vv.height - 30); }
        menu.style.maxHeight = Math.max(180, Math.floor(avail)) + 'px';
        menu.style.maxWidth = vv && vv.width ? Math.max(200, Math.floor(vv.width - 20)) + 'px' : '';
        menu.hidden = false;
        menuOpen = true;
        ui.classList.add('eny-open');
        arrow.setAttribute('aria-expanded', 'true');
        updateMenu();
        if (focusItem) {
            var cur = switches.snow || items[readStyle()];
            if (cur) { cur.focus(); }
        }
    }

    function closeMenu() {
        if (!menuOpen) { return; }
        menuOpen = false;
        if (menu) { menu.hidden = true; }
        if (ui) { ui.classList.remove('eny-open'); }
        if (arrow) { arrow.setAttribute('aria-expanded', 'false'); }
    }

    function onOutside(e) {
        if (menuOpen && ui && !ui.contains(e.target)) { closeMenu(); }
    }

    function onEsc(e) {
        if (menuOpen && (e.key === 'Escape' || e.key === 'Esc' || e.keyCode === 27)) {
            e.stopPropagation();
            closeMenu();
            if (arrow) { arrow.focus(); }
        }
    }

    function onMenuKey(e) {
        var k = e.key;
        if (k !== 'ArrowDown' && k !== 'ArrowUp' && k !== 'Home' && k !== 'End') { return; }
        e.preventDefault();
        var list = [switches.snow, switches.garland].concat(STYLE_IDS.map(function (id) { return items[id]; })).filter(Boolean);
        var idx = list.indexOf(document.activeElement);
        if (k === 'ArrowDown') { idx = (idx + 1) % list.length; }
        else if (k === 'ArrowUp') { idx = idx <= 0 ? list.length - 1 : idx - 1; }
        else if (k === 'Home') { idx = 0; }
        else { idx = list.length - 1; }
        list[idx].focus();
    }

    /** Выбор стиля: сохраняется для сотрудника и сразу применяется; выключенный снег включается (гирлянда не меняется). */
    function selectStyle(id) {
        if (!validStyle(id)) { return; }
        writeStyle(id);
        if (!readSnow()) { writeSnow(true); }
        closeMenu();
        apply();
        restyleSnow();
        if (arrow) { arrow.focus(); }
    }

    function updateSwitches() {
        var st = { snow: readSnow(), garland: readGarland() };
        for (var k in st) {
            if (!Object.prototype.hasOwnProperty.call(st, k) || !switches[k]) { continue; }
            switches[k].setAttribute('aria-checked', st[k] ? 'true' : 'false');
            switches[k].classList.toggle('eny-on', st[k]);
        }
    }

    function updateMenu() {
        updateSwitches();
        var cur = readStyle();
        for (var i = 0; i < STYLE_IDS.length; i++) {
            var it = items[STYLE_IDS[i]];
            if (!it) { continue; }
            var on = STYLE_IDS[i] === cur;
            it.classList.toggle('eny-selected', on);
            it.setAttribute('aria-checked', on ? 'true' : 'false');
        }
    }

    // Мобильная веб-версия портала шире экрана (layout viewport ~1260px): fixed-элемент справа от экрана
    // не виден. Ставим капсулу от видимой области (visualViewport).
    function placeUi() {
        if (!ui) { return; }
        var mob = isMobile();
        ui.classList.toggle('eny-m', mob);
        var vv = window.visualViewport;
        if (!vv || !vv.width) { ui.style.left = ''; ui.style.top = ''; ui.style.right = ''; ui.style.bottom = ''; return; }
        var margin = mob ? 10 : 14;
        var w = ui.offsetWidth || 76;
        var h = ui.offsetHeight || 38;
        var bottomGap = mob ? 76 : 84;
        ui.style.right = 'auto';
        ui.style.bottom = 'auto';
        ui.style.left = Math.round(vv.offsetLeft + vv.width - w - margin) + 'px';
        ui.style.top = Math.round(vv.offsetTop + vv.height - h - bottomGap) + 'px';
    }

    function updateUi(on) {
        if (!button) { return; }
        // зачёркнутая ❄ только когда выключены и снег, и гирлянда
        button.classList.toggle('eny-off', !on);
        var label = on ? t('toggle_off', 'Выключить новогодние эффекты') : t('toggle_on', 'Включить новогодние эффекты');
        button.setAttribute('aria-label', label);
        button.setAttribute('aria-pressed', on ? 'true' : 'false');
        updateMenu();
    }

    // ---------- общее состояние ----------
    var dead = false; // период закончился при открытой вкладке: эффекты убраны до перезагрузки страницы

    function expired() {
        return EXPIRES_AT > 0 && Date.now() > EXPIRES_AT;
    }

    function teardown() {
        removeSnow(); removeGarland(); removeUi();
    }

    function apply() {
        if (!document.body || dead) { return; }
        if (expired()) {
            dead = true;
            teardown();
            return;
        }
        if (reducedMotion.matches) {
            // prefers-reduced-motion: снега и гирлянды нет, кнопку и меню не показываем (включать нечего)
            teardown();
            return;
        }
        buildUi();
        placeUi();
        var snowOn = readSnow(), garlandOn = readGarland();
        updateUi(snowOn || garlandOn);
        if (snowOn) { startSnow(); } else { removeSnow(); }
        if (garlandOn) { buildGarland(); } else { removeGarland(); }
    }

    function onResize() {
        placeUi();
        if (snow.canvas) { resizeSnow(); }
        if (garland) { removeGarland(); if (readGarland() && !reducedMotion.matches && !dead) { buildGarland(); } }
    }

    function onVisibility() {
        if (document.hidden) {
            pauseSnow();
        } else if (snow.canvas) {
            startSnow();
        }
    }

    function listen(m, fn) {
        if (m.addEventListener) { m.addEventListener('change', fn); }
        else if (m.addListener) { m.addListener(fn); }
    }

    function init() {
        configure();
        apply();
        window.addEventListener('resize', onResize);
        if (window.visualViewport) {
            window.visualViewport.addEventListener('resize', placeUi);
            window.visualViewport.addEventListener('scroll', placeUi);
        }
        document.addEventListener('visibilitychange', onVisibility);
        listen(reducedMotion, apply);
        listen(coarse, onResize);
        window.addEventListener('storage', function (e) {
            if (e.key === STORAGE_KEY || e.key === GARLAND_KEY || e.key === null) { apply(); }
            if (e.key === STYLE_KEY) { restyleSnow(); updateMenu(); }
        });
        // конец периода при открытой вкладке (момент приходит с сервера, сравнение по абсолютному времени)
        window.setInterval(function () { if (!dead && expired()) { apply(); } }, 30 * 1000);
    }

    // Для проверок: состояние эффектов без вмешательства в DOM.
    window.EfremozNewyear = {
        state: function () {
            return {
                enabled: readSnow(),
                snowOn: readSnow(),
                garlandOn: readGarland(),
                defaultEnabled: DEFAULT_ENABLED,
                defaultGarland: DEFAULT_GARLAND,
                showButton: SHOW_BUTTON,
                ui: !!ui,
                style: readStyle(),
                defaultStyle: DEFAULT_STYLE,
                reducedMotion: !!reducedMotion.matches,
                mobile: isMobile(),
                snow: !!snow.canvas,
                snowRunning: snow.running,
                particles: snow.canvas ? countParticles() : 0,
                groups: snow.groups.map(function (g) { return g.length; }),
                garland: !!garland,
                button: !!button,
                menuOpen: menuOpen,
                expired: dead
            };
        },
        plan: plan,
        styles: STYLE_IDS.slice(),
        refresh: apply
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
