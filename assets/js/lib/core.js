/* ============================================
   牌局记账 - 核心工具函数
   依赖: 无
   ============================================ */
'use strict';

// ---------- DOM 工具 ----------
const $  = (s, p = document) => p.querySelector(s);
const $$ = (s, p = document) => Array.from(p.querySelectorAll(s));

function el(tag, props = {}, children = []) {
    const e = document.createElement(tag);
    Object.entries(props).forEach(([k, v]) => {
        if (k === 'class') e.className = v;
        else if (k === 'style' && typeof v === 'object') Object.assign(e.style, v);
        else if (k === 'on') Object.entries(v).forEach(([evt, fn]) => e.addEventListener(evt, fn));
        else if (k === 'dataset') Object.entries(v).forEach(([d, dv]) => e.dataset[d] = dv);
        else if (k === 'html') e.innerHTML = v;
        else if (k in e) e[k] = v;
        else e.setAttribute(k, v);
    });
    (Array.isArray(children) ? children : [children]).forEach(c => {
        if (c == null) return;
        if (typeof c === 'string' || typeof c === 'number') e.appendChild(document.createTextNode(c));
        else e.appendChild(c);
    });
    return e;
}

function tpl(id) {
    const t = document.getElementById(id);
    return t.content.firstElementChild.cloneNode(true);
}

function toast(msg, type = 'info', dur = 2000) {
    const box = $('#toast-container');
    const t = el('div', { class: `toast ${type}` }, msg);
    box.appendChild(t);
    setTimeout(() => t.remove(), dur + 400);
}

// ---------- 格式化 ----------
function fmtTime(s) {
    if (!s) return '';
    const d = new Date(s.replace(/-/g, '/'));
    const today = new Date();
    if (d.toDateString() === today.toDateString()) {
        return d.toTimeString().slice(0, 5);
    }
    return `${d.getMonth() + 1}/${d.getDate()} ${d.toTimeString().slice(0, 5)}`;
}

function scoreClass(n) {
    if (n > 0) return 'positive';
    if (n < 0) return 'negative';
    return 'zero';
}

// ---------- 金额 ----------
// 运行时配置，由 loadAppConfig() 从服务端拉取同步
var AppConfig = {
    baseAmount: 1,
    siteName: '牌局记账',
    roomCodeLen: 4,
    loaded: false
};

function loadAppConfig() {
    // 用原生 fetch 避免循环依赖（API 模块依赖 toast，toast 在 core 中）
    return fetch(API_BASE + 'api/config.php?action=public')
        .then(function(r) { return r.json(); })
        .then(function(j) {
            if (j.code === 0 && j.data) {
                AppConfig.baseAmount = j.data.base_amount;
                AppConfig.siteName = j.data.site_name;
                AppConfig.roomCodeLen = j.data.room_code_len;
                AppConfig.loaded = true;
            }
        }).catch(function() {
            // 配置加载失败使用默认值
        });
}

function baseAmount() {
    return AppConfig.baseAmount;
}

function fmtMoneySigned(n) {
    n = parseInt(n, 10) || 0;
    const sign = n > 0 ? '+' : '';
    return sign + '' + (n * baseAmount());
}

function fmtMoney(n) {
    n = parseInt(n, 10) || 0;
    return '' + (n * baseAmount());
}

// ---------- Modal 弹窗管理 ----------
const Modal = {
    show(content) {
        this.close();
        document.body.appendChild(content);
        this._root = content;
        const mask = content.querySelector('.modal-mask');
        if (mask) mask.addEventListener('click', () => this.close());
        this._esc = (e) => { if (e.key === 'Escape') this.close(); };
        document.addEventListener('keydown', this._esc);
    },
    close() {
        if (this._root) { this._root.remove(); this._root = null; }
        if (this._esc) { document.removeEventListener('keydown', this._esc); this._esc = null; }
    }
};

// ---------- 自定义确认弹窗 ----------
function myConfirm(msg, danger = false) {
    return new Promise((resolve) => {
        const mask = el('div', { class: 'modal-mask' });
        const box = el('div', { class: 'modal modal-confirm' }, [
            el('div', { class: 'modal-header' }, [
                el('h2', {}, '提示'),
            ]),
            el('div', { class: 'modal-body' }, [
                el('p', { style: { marginBottom: '1rem', textAlign: 'center' } }, msg),
            ]),
            el('div', { class: 'modal-footer' }, [
                el('button', {
                    class: 'btn btn-ghost',
                    on: { click: () => { close(); resolve(false); } }
                }, '取消'),
                el('button', {
                    class: danger ? 'btn btn-danger' : 'btn btn-primary',
                    on: { click: () => { close(); resolve(true); } }
                }, '确定'),
            ]),
        ]);
        mask.appendChild(box);
        document.body.appendChild(mask);
        function close() { mask.remove(); }
        mask.addEventListener('click', (e) => { if (e.target === mask) { close(); resolve(false); } });
    });
}

// ---------- 留言板身份 Token ----------
const MSG_TOKEN_KEY = 'mahjong_msg_token_v1';
function getMsgToken() {
    let token = localStorage.getItem(MSG_TOKEN_KEY);
    if (!token) {
        // 使用 crypto API 生成安全随机 Token（优于 Math.random）
        const arr = new Uint8Array(16);
        if (window.crypto && window.crypto.getRandomValues) {
            window.crypto.getRandomValues(arr);
        } else {
            // 降级方案
            for (let i = 0; i < 16; i++) arr[i] = Math.floor(Math.random() * 256);
        }
        token = Array.from(arr, function(b) { return b.toString(16).padStart(2, '0'); }).join('');
        try { localStorage.setItem(MSG_TOKEN_KEY, token); } catch (e) { /* quota exceeded / private mode */ }
    }
    return token;
}

// ---------- Web Audio 音效 ----------
let _audioCtx = null;
function _getAudioCtx() {
    if (!_audioCtx) {
        _audioCtx = new (window.AudioContext || window.webkitAudioContext)();
    }
    if (_audioCtx.state === 'suspended') {
        _audioCtx.resume();
    }
    return _audioCtx;
}

function playReceiveSound() {
    try {
        const ctx = _getAudioCtx();
        const now = ctx.currentTime;
        const notes = [
            { freq: 880, start: 0,    dur: 0.08, vol: 0.3 },
            { freq: 660, start: 0.09, dur: 0.20, vol: 0.25 },
        ];
        notes.forEach(n => {
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.type = 'sine';
            osc.frequency.setValueAtTime(n.freq, now + n.start);
            gain.gain.setValueAtTime(n.vol, now + n.start);
            gain.gain.exponentialRampToValueAtTime(0.001, now + n.start + n.dur);
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start(now + n.start);
            osc.stop(now + n.start + n.dur);
        });
    } catch (e) {
        // 音效非核心功能，静默失败
    }
}
