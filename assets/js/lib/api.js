/* ============================================
   牌局记账 - API 通信模块
   依赖: core.js (toast, AppConfig)
   ============================================ */
'use strict';

const API_BASE = './';  // 默认相对路径; 若部署在子目录可改
const API = {
    async call(module, action, data = {}, method = 'POST') {
        const url = `${API_BASE}api/${module}.php?action=${action}`;
        const opts = {
            method,
            headers: { 'Content-Type': 'application/json' },
        };
        if (method === 'POST') opts.body = JSON.stringify(data);
        const r = await fetch(url, opts);
        const j = await r.json();
        if (j.code !== 0) {
            throw new Error(j.msg || '请求失败');
        }
        return j.data;
    },
    get(module, action, params = {}) {
        const qs = new URLSearchParams(params).toString();
        return fetch(`${API_BASE}api/${module}.php?action=${action}&${qs}`)
            .then(r => r.json())
            .then(j => { if (j.code !== 0) throw new Error(j.msg); return j.data; });
    }
};
