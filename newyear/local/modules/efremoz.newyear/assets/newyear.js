/*
 * efremoz.newyear — «Новогоднее настроение»: снег (canvas), гирлянда вдоль верхней панели, кнопка-снежинка.
 * Без зависимостей. Работает только в верхнем окне. Состояние кнопки — localStorage.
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

    var cfg = window.EFREMOZ_NEWYEAR || {};
    var season = cfg.season || { startMonth: 12, startDay: 1, endMonth: 1, endDay: 15 };
    var STORAGE_KEY = cfg.storageKey || 'efremoz.newyear.enabled';
    var SNOW_DESKTOP = cfg.snowDesktop || 90;
    var SNOW_MOBILE = cfg.snowMobile || 25;
    var MOBILE_MAX_WIDTH = cfg.mobileMaxWidth || 767;

    var mq = function (q) {
        return window.matchMedia ? window.matchMedia(q) : { matches: false, addEventListener: null, addListener: null };
    };
    var reducedMotion = mq('(prefers-reduced-motion: reduce)');
    var coarse = mq('(pointer: coarse)');

    function inSeason(d) {
        var v = (d.getMonth() + 1) * 100 + d.getDate();
        var s = season.startMonth * 100 + season.startDay;
        var e = season.endMonth * 100 + season.endDay;
        if (s <= e) { return v >= s && v <= e; }
        return v >= s || v <= e; // окно через Новый год (декабрь → январь)
    }

    function readEnabled() {
        try {
            var v = window.localStorage.getItem(STORAGE_KEY);
            return v === null ? true : v === '1';
        } catch (e) {
            return true;
        }
    }

    function writeEnabled(on) {
        try { window.localStorage.setItem(STORAGE_KEY, on ? '1' : '0'); } catch (e) { /* приватный режим */ }
    }

    function viewW() { return document.documentElement.clientWidth || window.innerWidth; }
    function viewH() { return document.documentElement.clientHeight || window.innerHeight; }

    function isMobile() {
        return viewW() <= MOBILE_MAX_WIDTH || !!coarse.matches;
    }

    // ---------- снег ----------
    var snow = {
        canvas: null, ctx: null, flakes: [], raf: 0, last: 0, running: false, count: 0, w: 0, h: 0, dpr: 1
    };

    function makeFlake(randomY) {
        var depth = 0.4 + Math.random() * 0.6; // ближние крупнее и быстрее
        return {
            x: Math.random() * snow.w,
            y: randomY ? Math.random() * snow.h : -10,
            r: 1.2 + depth * 2.8,
            speed: 18 + depth * 42,        // px/с
            drift: (Math.random() - 0.5) * 18,
            phase: Math.random() * Math.PI * 2,
            alpha: 0.45 + depth * 0.5
        };
    }

    function targetCount() {
        var base = isMobile() ? SNOW_MOBILE : SNOW_DESKTOP;
        var area = (snow.w * snow.h) / (1440 * 900);
        return Math.max(4, Math.round(base * Math.min(1.6, Math.max(0.25, area))));
    }

    function resizeSnow() {
        if (!snow.canvas) { return; }
        snow.dpr = Math.min(window.devicePixelRatio || 1, 2);
        snow.w = viewW();
        snow.h = viewH();
        snow.canvas.width = Math.round(snow.w * snow.dpr);
        snow.canvas.height = Math.round(snow.h * snow.dpr);
        snow.ctx.setTransform(snow.dpr, 0, 0, snow.dpr, 0, 0);
        var n = targetCount();
        while (snow.flakes.length < n) { snow.flakes.push(makeFlake(true)); }
        if (snow.flakes.length > n) { snow.flakes.length = n; }
        snow.count = n;
    }

    function drawSnow(ts) {
        if (!snow.running) { return; }
        var dt = snow.last ? Math.min((ts - snow.last) / 1000, 0.1) : 0;
        snow.last = ts;
        var ctx = snow.ctx;
        ctx.clearRect(0, 0, snow.w, snow.h);
        ctx.fillStyle = '#ffffff';
        for (var i = 0; i < snow.flakes.length; i++) {
            var f = snow.flakes[i];
            f.y += f.speed * dt;
            f.phase += dt * 0.8;
            f.x += (f.drift + Math.sin(f.phase) * 10) * dt;
            if (f.y - f.r > snow.h) { f.y = -f.r; f.x = Math.random() * snow.w; }
            if (f.x < -10) { f.x = snow.w + 10; } else if (f.x > snow.w + 10) { f.x = -10; }
            ctx.globalAlpha = f.alpha;
            ctx.beginPath();
            ctx.arc(f.x, f.y, f.r, 0, Math.PI * 2);
            ctx.fill();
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
        snow.canvas = null; snow.ctx = null; snow.flakes = []; snow.count = 0;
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
            var t = (seg - 60) / 60;
            var y = 2 + 22 * (1 - t * t);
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

    // ---------- кнопка ----------
    var button = null;

    function buildButton() {
        if (button) { return; }
        button = document.createElement('button');
        button.type = 'button';
        button.id = 'efremoz-newyear-toggle';
        button.textContent = '\u2744';
        button.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            writeEnabled(!readEnabled());
            apply();
        });
        document.body.appendChild(button);
    }

    // Мобильная веб-версия портала шире экрана (layout viewport ~1260px): fixed-элемент справа от экрана
    // не виден. Ставим кнопку от видимой области (visualViewport).
    function placeButton() {
        if (!button) { return; }
        var vv = window.visualViewport;
        if (!vv || !vv.width) { button.style.left = ''; button.style.top = ''; return; }
        var margin = viewW() <= MOBILE_MAX_WIDTH ? 10 : 14;
        var w = button.offsetWidth || 38;
        var h = button.offsetHeight || 38;
        var bottomGap = viewW() <= MOBILE_MAX_WIDTH ? 76 : 84;
        button.style.right = 'auto';
        button.style.bottom = 'auto';
        button.style.left = Math.round(vv.offsetLeft + vv.width - w - margin) + 'px';
        button.style.top = Math.round(vv.offsetTop + vv.height - h - bottomGap) + 'px';
    }

    function removeButton() {
        if (button && button.parentNode) { button.parentNode.removeChild(button); }
        button = null;
    }

    function updateButton(on) {
        if (!button) { return; }
        button.classList.toggle('eny-off', !on);
        var label = on ? 'Выключить новогодние эффекты' : 'Включить новогодние эффекты';
        button.title = label;
        button.setAttribute('aria-label', label);
        button.setAttribute('aria-pressed', on ? 'true' : 'false');
    }

    // ---------- общее состояние ----------
    function apply() {
        if (!document.body) { return; }
        var seasonOk = inSeason(new Date());
        if (!seasonOk) {
            // вне окна 1 декабря – 15 января эффекты и кнопка не показываются
            removeSnow(); removeGarland(); removeButton();
            return;
        }
        buildButton();
        placeButton();
        var on = readEnabled() && !reducedMotion.matches;
        updateButton(readEnabled());
        if (on) {
            startSnow();
            buildGarland();
        } else {
            removeSnow();
            removeGarland();
        }
    }

    function onResize() {
        placeButton();
        if (snow.canvas) { resizeSnow(); }
        if (garland) { removeGarland(); if (readEnabled() && !reducedMotion.matches && inSeason(new Date())) { buildGarland(); } }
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
        apply();
        window.addEventListener('resize', onResize);
        if (window.visualViewport) {
            window.visualViewport.addEventListener('resize', placeButton);
            window.visualViewport.addEventListener('scroll', placeButton);
        }
        document.addEventListener('visibilitychange', onVisibility);
        listen(reducedMotion, apply);
        listen(coarse, onResize);
        window.addEventListener('storage', function (e) { if (e.key === STORAGE_KEY) { apply(); } });
        // переход через полночь 15/16 января при открытой вкладке
        window.setInterval(apply, 10 * 60 * 1000);
    }

    // Для проверок: состояние эффектов без вмешательства в DOM.
    window.EfremozNewyear = {
        state: function () {
            return {
                season: inSeason(new Date()),
                enabled: readEnabled(),
                reducedMotion: !!reducedMotion.matches,
                mobile: isMobile(),
                snow: !!snow.canvas,
                snowRunning: snow.running,
                flakes: snow.canvas ? snow.flakes.length : 0,
                garland: !!garland,
                button: !!button
            };
        },
        refresh: apply
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
