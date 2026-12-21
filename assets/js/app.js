/* ============================================
   牌局记账 - 路由 & 视图
   依赖: core.js, api.js, state.js, poll.js
   ============================================ */
'use strict';

// ---------- 路由 ----------
const Router = {
    routes: [],
    on(re, handler) { this.routes.push({ re, handler }); },
    go(path) { location.hash = path; },
    dispatch() {
        const hash = location.hash.slice(1) || '/';
        for (const r of this.routes) {
            const m = hash.match(r.re);
            if (m) { r.handler(...m.slice(1)); return; }
        }
        View.home();
    }
};
window.addEventListener('hashchange', () => Router.dispatch());

// ---------- 微信授权预填 ----------
function readWxProfile() {
    try {
        const p = new URLSearchParams(location.search);
        const nick = (p.get('wx_nick') || '').trim();
        const avatar = (p.get('wx_avatar') || '').trim();
        if (nick || avatar) {
            history.replaceState(null, '', location.pathname + location.hash);
        }
        return { nick, avatar };
    } catch (e) { return { nick: '', avatar: '' }; }
}
const WX_PROFILE = readWxProfile();

const View = {};

// ========== 首页 ==========
View.home = function() {
    cleanupRoomListeners();
    const app = $('#app');
    app.classList.add('home-bg');
    app.classList.remove('room-bg');
    app.innerHTML = '';
    app.appendChild(tpl('tpl-home'));

    const userKey = 'mahjong_home_user_v1';
    let user = null;
    try { user = JSON.parse(localStorage.getItem(userKey)); } catch (e) {}
    if (!user) user = { name: '帅逼', avatar: '👨‍💼' };
    $('#home-user-name').textContent = user.name;
    $('#home-user-avatar').textContent = user.avatar;

    setHomeStats('—', null, 0);
    loadHomeStats();
    loadVisitorCount();

    $('#home-btn-edit').addEventListener('click', () => openEditProfile(userKey, user));

    const curCard = $('#home-menu-current');
    if (State.currentRoom && State.currentRoom.code) {
        curCard.classList.add('has-room');
        curCard.addEventListener('click', () => Router.go('/room/' + State.currentRoom.code));
    } else {
        curCard.addEventListener('click', () => toast('还没有房间，先创建或加入一个吧', 'info'));
    }

    $('#home-menu-create').addEventListener('click', () => openCreateModal());
    $('#home-menu-history').addEventListener('click', () => {
        if (State.currentRoom && State.currentRoom.code) {
            State._openHistoryOnEnter = true;
            Router.go('/room/' + State.currentRoom.code);
        } else {
            toast('还没有战绩，先开一局', 'info');
        }
    });
    $('#home-menu-service').addEventListener('click', () => Router.go('/messages'));
    $('#home-menu-help').addEventListener('click', () => toast('房主开房后分享房间码，朋友输入码即可加入', 'info', 3000));

    const footerCard = document.querySelector('.footer-card');
    if (footerCard) footerCard.addEventListener('click', () => { location.href = 'https://5200.iepose.cn'; });
};

function setHomeStats(games, totalAmount, winCount) {
    const isNum = typeof totalAmount === 'number' && !isNaN(totalAmount);
    const net = isNum ? totalAmount : 0;
    const absNet = Math.abs(net);
    const rate = (typeof games === 'number' && games > 0)
        ? Math.round(winCount / games * 100) + '%'
        : (games === '—' ? '—' : '0%');

    $('#home-stat-games').textContent = games;
    $('#home-stat-win').textContent = (isNum && net >= 0) ? '' + net : '0';
    $('#home-stat-lose').textContent = (isNum && net < 0) ? '' + absNet : '0';

    const loseEl = $('#home-stat-lose');
    if (isNum && net < 0) {
        loseEl.style.color = '#34c759';
    } else {
        loseEl.style.color = '';
    }
    $('#home-stat-rate').textContent = rate;
}

async function loadHomeStats() {
    const cr = State.currentRoom;
    if (!cr || !cr.code || !cr.player_id) {
        setHomeStats('—', null, 0);
        return;
    }
    try {
        const data = await API.get('stats', 'player', { code: cr.code, player_id: cr.player_id });
        const p = data.player;
        const winAmount  = parseInt(p.win_amount, 10) || 0;
        const loseAmount = parseInt(p.lose_amount, 10) || 0;
        const totalAmount = winAmount - loseAmount;
        const winCount  = parseInt(p.win_count, 10) || 0;
        const loseCount = parseInt(p.lose_count, 10) || 0;
        const games = winCount + loseCount;
        setHomeStats(games, totalAmount, winCount);
    } catch (e) {
        setHomeStats('—', null, 0);
    }
}

async function loadVisitorCount() {
    try {
        const data = await API.get('visitor', 'record', { _t: Date.now() });
        const countEl = $('#visit-count');
        if (countEl && data.total !== undefined) {
            countEl.textContent = data.total;
        }
    } catch (e) { /* 静默失败 */ }
}

// ========== 个人资料 ==========
function openEditProfile(userKey, user) {
    const modal = tpl('tpl-edit');
    Modal.show(modal);
    const close = () => Modal.close();
    $('#edit-close', modal).addEventListener('click', close);
    $('#edit-mask', modal).addEventListener('click', close);
    $('#edit-cancel', modal).addEventListener('click', close);
    $('#edit-nick', modal).value = user.name;

    const pick = $('#edit-avatar-pick', modal);
    pick.querySelectorAll('.avatar-opt').forEach(opt => {
        if (opt.dataset.emoji === user.avatar) opt.classList.add('active');
        opt.addEventListener('click', () => {
            pick.querySelectorAll('.avatar-opt').forEach(o => o.classList.remove('active'));
            opt.classList.add('active');
        });
    });
    if (!pick.querySelector('.avatar-opt.active')) {
        pick.querySelector('.avatar-opt').classList.add('active');
    }
    $('#edit-save', modal).addEventListener('click', () => {
        const name = $('#edit-nick', modal).value.trim() || user.name;
        const activeOpt = pick.querySelector('.avatar-opt.active');
        const avatar = activeOpt ? activeOpt.dataset.emoji : (user.avatar || '👨‍💼');
        const u = { name, avatar };
        try { localStorage.setItem(userKey, JSON.stringify(u)); } catch (e) {}
        localStorage.setItem('mahjong_last_nick', name);
        $('#home-user-name').textContent = name;
        $('#home-user-avatar').textContent = avatar;
        Modal.close();
        toast('已保存', 'success');
    });
}

// ========== 创建/加入房间 ==========
function openCreateModal() {
    // 已在房间中则不允许创建/加入新房间
    if (State.currentRoom && State.currentRoom.code) return;
    const modal = tpl('tpl-create');
    Modal.show(modal);
    const close = () => Modal.close();
    $('#cj-close', modal).addEventListener('click', close);
    $('#cj-mask', modal).addEventListener('click', close);

    $$('.cj-tab', modal).forEach(btn => {
        btn.addEventListener('click', () => {
            $$('.cj-tab', modal).forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            $$('.cj-pane', modal).forEach(p => p.classList.remove('active'));
            $(`.cj-pane[data-cj-pane="${btn.dataset.cj}"]`, modal).classList.add('active');
        });
    });

    ['cj-owner-avatar', 'cj-join-avatar'].forEach(id => {
        const wrap = $(`#${id}`, modal);
        if (!wrap) return;
        $$('.avatar-opt', wrap).forEach(opt => {
            opt.addEventListener('click', () => {
                $$('.avatar-opt', wrap).forEach(o => o.classList.remove('active'));
                opt.classList.add('active');
            });
        });
    });

    const uKey = 'mahjong_home_user_v1';
    let homeUser = null;
    try { homeUser = JSON.parse(localStorage.getItem(uKey)); } catch (e) {}
    const lastNick = (homeUser && homeUser.name) || WX_PROFILE.nick || localStorage.getItem('mahjong_last_nick') || '';
    if (lastNick) {
        $('#cj-owner-nick', modal).value = lastNick;
        $('#cj-join-nick', modal).value = lastNick;
    }

    $('#cj-btn-create', modal).addEventListener('click', async () => {
        const nick = $('#cj-owner-nick', modal).value.trim();
        if (!nick) return toast('请填写你的昵称', 'error');
        const avatarOpt = $('.avatar-opt.active', $('#cj-owner-avatar', modal));
        const avatar = avatarOpt ? avatarOpt.dataset.emoji : '👨‍💼';
        try {
            $('#cj-btn-create', modal).disabled = true;
            const data = await API.call('room', 'create', { nickname: nick, avatar });
            State.currentRoom = {
                code: data.code, user_token: data.user_token, player_id: data.player_id,
                owner_token: data.owner_token, is_owner: true, nickname: nick, avatar,
            };
            localStorage.setItem('mahjong_last_nick', nick);
            try {
                const u = JSON.parse(localStorage.getItem('mahjong_home_user_v1') || '{}');
                u.name = nick; u.avatar = avatar;
                localStorage.setItem('mahjong_home_user_v1', JSON.stringify(u));
            } catch (e) {}
            saveState();
            Modal.close();
            Router.go('/room/' + data.code);
        } catch (e) {
            toast(e.message, 'error');
        } finally {
            $('#cj-btn-create', modal).disabled = false;
        }
    });

    $('#cj-btn-join', modal).addEventListener('click', async () => {
        const code = $('#cj-room-code', modal).value.trim().toUpperCase();
        const nick = $('#cj-join-nick', modal).value.trim();
        if (!code) return toast('请输入房间码', 'error');
        if (!nick) return toast('请填写你的昵称', 'error');
        const avatarOpt = $('.avatar-opt.active', $('#cj-join-avatar', modal));
        const avatar = avatarOpt ? avatarOpt.dataset.emoji : '👨‍💼';
        try {
            $('#cj-btn-join', modal).disabled = true;
            const payload = { code, nickname: nick, avatar };
            if (State.currentRoom && State.currentRoom.code === code && State.currentRoom.user_token) {
                payload.user_token = State.currentRoom.user_token;
            }
            const data = await API.call('room', 'join', payload);
            State.currentRoom = {
                code: data.code, user_token: data.user_token, player_id: data.player_id,
                is_owner: false, nickname: nick, avatar,
            };
            localStorage.setItem('mahjong_last_nick', nick);
            try {
                const u = JSON.parse(localStorage.getItem('mahjong_home_user_v1') || '{}');
                u.name = nick; u.avatar = avatar;
                localStorage.setItem('mahjong_home_user_v1', JSON.stringify(u));
            } catch (e) {}
            saveState();
            if (data.reconnected) toast('已恢复身份，继续游戏', 'success');
            Modal.close();
            Router.go('/room/' + data.code);
        } catch (e) {
            toast(e.message, 'error');
        } finally {
            $('#cj-btn-join', modal).disabled = false;
        }
    });

    const codeInp = $('#cj-room-code', modal);
    if (codeInp) {
        codeInp.addEventListener('input', () => {
            codeInp.value = codeInp.value.toUpperCase().replace(/[^A-Z0-9]/g, '');
        });
    }
}

// ========== 房间页 ==========
View.room = async function(code) {
    if (!State.currentRoom || State.currentRoom.code !== code) {
        toast('请先加入该房间', 'error');
        Router.go('/');
        return;
    }
    const app = $('#app');
    app.classList.remove('home-bg');
    app.classList.add('room-bg');
    app.innerHTML = '';
    app.appendChild(tpl('tpl-room'));

    cleanupRoomListeners();

    $('#room-code-show').textContent = code;
    $('#btn-menu').addEventListener('click', () => openMenuSheet());

    const ok = await tryReconnect();
    if (!ok) return;

    // 拉取房间详情（失败则退出，防止 State.roomData 为 null 导致轮询崩溃）
    try {
        await fetchRoomInfo();
    } catch (e) {
        Router.go('/');
        return;
    }
    startAdaptivePoll();

    document.addEventListener('visibilitychange', onVisibilityChange);
    window.addEventListener('online',  onNetworkOnline);
    window.addEventListener('offline', onNetworkOffline);

    if (State._openHistoryOnEnter) {
        State._openHistoryOnEnter = false;
        setTimeout(() => openHistoryModal(), 400);
    }
};

async function tryReconnect() {
    try {
        const data = await API.call('room', 'reconnect', {
            code: State.currentRoom.code,
            user_token: State.currentRoom.user_token,
        });
        State.currentRoom.player_id  = data.player.id;
        State.currentRoom.is_owner   = data.player.is_owner === 1;
        State.currentRoom.nickname   = data.player.nickname;
        State.currentRoom.avatar     = data.player.avatar;
        saveState();
        return true;
    } catch (e) {
        const msg = e.message || '';
        if (msg.includes('房间已关闭')) {
            toast('房间已关闭,即将返回首页', 'error');
        } else {
            toast('你已不在该房间 (' + msg + '),请重新加入', 'error');
        }
        clearState();
        setTimeout(() => Router.go('/'), 1200);
        return false;
    }
}

// ========== 玩家面板渲染 ==========
function renderRoom(data) {
    const board = $('#players-board');
    board.innerHTML = '';

    if (!data.players || data.players.length === 0) {
        board.appendChild(el('div', { class: 'empty-tip' }, '暂无玩家'));
    } else {
        const myId = State.currentRoom.player_id;
        const sorted = [...data.players].sort((a, b) => b.total_score - a.total_score);
        sorted.forEach(p => {
            const isSelf = p.id === myId;
            const cls = 'player-card'
                + (isSelf ? ' is-self' : '')
                + (p.is_owner ? ' is-owner' : '')
                + (p.is_online ? '' : ' is-offline');
            const card = el('div', { class: cls, dataset: { pid: p.id } }, [
                el('div', { class: 'player-avatar' }, p.avatar || '👨‍💼'),
                el('div', { class: 'player-name' }, p.nickname),
                el('div', { class: `player-score ${scoreClass(p.total_score)}` }, fmtMoneySigned(p.total_score)),
            ]);
            if (isSelf) {
                card.style.cursor = 'pointer';
                card.addEventListener('click', function() {
                    if (State.roomData) openGroupTransferModal(State.roomData);
                });
            } else {
                card.addEventListener('click', () => openNumpadTransfer(p));
            }
            board.appendChild(card);
        });
    }
}

// ========== 九宫格转账 ==========
let numpadState = null;

function openNumpadTransfer(targetPlayer) {
    if (!State.roomData || !State.roomData.players || State.roomData.players.length < 2) {
        return toast('至少 2 名玩家才能转账', 'error');
    }
    const ba = baseAmount();
    const me = State.currentRoom;
    const myPlayer = State.roomData.players.find(p => p.id === me.player_id);

    const modal = tpl('tpl-numpad');
    Modal.show(modal);

    $('#numpad-target-name', modal).textContent = `给 ${targetPlayer.avatar || ''} ${targetPlayer.nickname}`;

    numpadState = {
        targetId: targetPlayer.id,
        amount: 0,
        amountStr: '',
        baseAmount: ba,
    };

    const close = () => { Modal.close(); numpadState = null; };

    $('#numpad-close', modal).addEventListener('click', close);
    $('#numpad-mask', modal).addEventListener('click', close);
    $('#numpad-cancel', modal).addEventListener('click', close);

    $$('.numpad-key[data-key]', modal).forEach(btn => {
        btn.addEventListener('click', () => {
            const key = btn.dataset.key;
            if (key === 'del') {
                numpadState.amountStr = numpadState.amountStr.slice(0, -1);
            } else {
                if (numpadState.amountStr === '0') {
                    numpadState.amountStr = key;
                } else {
                    numpadState.amountStr += key;
                }
            }
            updateNumpadDisplay(modal);
        });
    });

    $('#numpad-confirm', modal).addEventListener('click', async () => {
        const amount = parseInt(numpadState.amountStr, 10) || 0;
        if (amount <= 0) return toast('请输入转账金额', 'error');
        const units = Math.round(amount / ba);
        if (units <= 0) return toast('转账金额至少为 ' + ba, 'error');
        if (Math.abs(units * ba - amount) > 0.01) return toast('金额必须是 ' + ba + ' 的整数倍', 'error');
        try {
            $('#numpad-confirm', modal).disabled = true;
            const result = await API.call('transfer', 'create', {
                code: State.currentRoom.code,
                user_token: State.currentRoom.user_token,
                from_player_id: me.player_id,
                to_player_id: numpadState.targetId,
                units,
                note: '',
            });
            Modal.close();
            numpadState = null;
            State.lastSeenRound = State.roomData.current_round || 0;
            toast('转账成功', 'success', 1500);

            await triggerImmediatePoll();

            // 在目标玩家卡片上显示撤回按钮（6秒后自动隐藏）
            const targetCard = document.querySelector('.player-card[data-pid="' + targetPlayer.id + '"]');
            if (targetCard) {
                const undoBtn = el('button', { class: 'card-undo-btn' }, '撤回');
                undoBtn.addEventListener('click', async () => {
                    undoBtn.remove();
                    try {
                        await API.call('transfer', 'cancel', {
                            code: State.currentRoom.code,
                            user_token: State.currentRoom.user_token,
                            transfer_id: result.transfer_id,
                        });
                        toast('已撤回转账', 'info');
                        await triggerImmediatePoll();
                    } catch (err) {
                        toast(err.message, 'error');
                    }
                });
                const scoreEl = targetCard.querySelector('.player-score');
                if (scoreEl) {
                    targetCard.insertBefore(undoBtn, scoreEl);
                } else {
                    targetCard.appendChild(undoBtn);
                }
                setTimeout(() => { if (undoBtn.parentNode) undoBtn.remove(); }, 6000);
            }

        } catch (e) {
            toast(e.message, 'error');
            const btn = $('#numpad-confirm', modal);
            if (btn) btn.disabled = false;
        }
    });

    updateNumpadDisplay(modal);
}

function updateNumpadDisplay(modal) {
    const amt = parseInt(numpadState.amountStr, 10) || 0;
    const ba = numpadState.baseAmount;
    const units = ba > 0 ? Math.round(amt / ba) : 0;
    const valid = units > 0 && Math.abs(units * ba - amt) < 0.01;

    $('#numpad-amount', modal).textContent = amt;
    $('#numpad-hint', modal).textContent = (amt > 0 && !valid)
        ? '金额需为 ' + ba + ' 的整数倍'
        : '';
    $('#numpad-confirm', modal).disabled = !valid;
}

// ========== 群转账 ==========
function openGroupTransferModal(data) {
    const me = State.currentRoom;
    const others = (data.players || []).filter(p => p.id !== me.player_id);
    if (others.length === 0) {
        return toast('没有其他玩家可以转账', 'info');
    }

    const modal = tpl('tpl-group-transfer');
    Modal.show(modal);

    const close = () => Modal.close();
    $('#gt-close', modal).addEventListener('click', close);
    $('#gt-mask', modal).addEventListener('click', close);
    $('#gt-cancel', modal).addEventListener('click', close);

    const ba = baseAmount();
    const selectedIds = new Set();

    function updateDisplay() {
        const units = Math.max(1, parseInt($('#gt-units', modal).value, 10) || 1);
        $('#gt-amount-per', modal).textContent = '= ' + (units * ba) + ' 元';

        const count = selectedIds.size;
        const totalAmount = count * units * ba;
        $('#gt-selected-count', modal).textContent = count;
        $('#gt-total-amount', modal).textContent = totalAmount;
        $('#gt-confirm', modal).disabled = count === 0 || units <= 0;

        $$('.gt-player-item', modal).forEach(function(item) {
            var pid = parseInt(item.dataset.pid);
            var info = item.querySelector('.gt-player-unit-info');
            if (info) {
                info.textContent = selectedIds.has(pid) ? (units + '份/' + (units * ba) + '元') : '';
            }
        });
    }

    $('#gt-qty-plus', modal).addEventListener('click', function() {
        var inp = $('#gt-units', modal);
        inp.value = Math.min(999, (parseInt(inp.value, 10) || 1) + 1);
        updateDisplay();
    });
    $('#gt-qty-minus', modal).addEventListener('click', function() {
        var inp = $('#gt-units', modal);
        inp.value = Math.max(1, (parseInt(inp.value, 10) || 1) - 1);
        updateDisplay();
    });
    $('#gt-units', modal).addEventListener('input', updateDisplay);

    var list = $('#gt-player-list', modal);
    others.forEach(function(p) {
        var item = el('div', { class: 'gt-player-item', dataset: { pid: p.id } }, [
            el('div', { class: 'gt-player-check' }, '\u2713'),
            el('span', { class: 'gt-player-avatar' }, p.avatar || '\uD83D\uDC68\u200D\uD83D\uDCBC'),
            el('span', { class: 'gt-player-name' }, p.nickname),
            el('span', { class: 'gt-player-unit-info' }, ''),
        ]);
        item.addEventListener('click', function() {
            if (selectedIds.has(p.id)) {
                selectedIds.delete(p.id);
                item.classList.remove('selected');
            } else {
                selectedIds.add(p.id);
                item.classList.add('selected');
            }
            updateDisplay();
        });
        list.appendChild(item);
    });

    updateDisplay();

    $('#gt-confirm', modal).addEventListener('click', async function() {
        var units = parseInt($('#gt-units', modal).value, 10) || 0;
        if (units <= 0) return toast('请输入有效份数', 'error');
        if (selectedIds.size === 0) return toast('请选择至少一个收款人', 'error');

        var transfers = [];
        selectedIds.forEach(function(pid) {
            transfers.push({ to_player_id: pid, units: units });
        });

        try {
            $('#gt-confirm', modal).disabled = true;
            var result = await API.call('transfer', 'batch', {
                code: State.currentRoom.code,
                user_token: State.currentRoom.user_token,
                transfers: transfers,
            });
            Modal.close();
            toast('群转账成功，已向 ' + result.total + ' 人转账', 'success', 2000);
            await triggerImmediatePoll();
        } catch (e) {
            toast(e.message, 'error');
            var btn = $('#gt-confirm', modal);
            if (btn) btn.disabled = false;
        }
    });
}

// ========== 菜单抽屉 ==========
function openMenuSheet() {
    const mask = $('#menu-mask');
    const sheet = $('#menu-sheet');
    const body = $('#menu-body');
    const cr = State.currentRoom;
    const isOwner = cr.is_owner;
    const data = State.roomData;
    const isClosed = data && data.status === 0;
    body.innerHTML = '';
    const list = el('div', { class: 'menu-list' });

    const items = [
        { emoji: '📋', label: '我的战绩', fn: async () => { close(); await openPlayerStatsModal(cr.player_id); } },
        { emoji: '🏆', label: '战绩排行', fn: () => { close(); openStatsModal(); } },
        { emoji: '📜', label: '历史记录', fn: () => { close(); openHistoryModal(); } },
        { emoji: '💰', label: '结算清单', fn: () => { close(); openSettleModal(); } },
        { emoji: '📤', label: '导出数据', fn: () => { close(); doExport(); } },
    ];
    if (isOwner) {
        // 重开房间（仅房主可见，房间关闭时显示）
        if (isClosed) {
            items.push({ emoji: '🔓', label: '重开房间', fn: async () => { close(); await doReopen(); } });
        }
        items.push({ emoji: '🧹', label: '清零所有分数', danger: true, fn: async () => { close(); await doReset(); } });
    }
    items.push({ emoji: '🚪', label: '退出房间', danger: true, fn: () => { close(); doExit(); } });

    items.forEach(it => {
        const b = el('button', { class: 'menu-item' + (it.danger ? ' danger' : '') }, [
            el('span', { class: 'menu-emoji' }, it.emoji),
            el('span', {}, it.label),
        ]);
        b.addEventListener('click', it.fn);
        list.appendChild(b);
    });
    body.appendChild(list);

    mask.classList.add('show');
    sheet.classList.add('show');
    mask.addEventListener('click', close, { once: true });

    function close() {
        mask.classList.remove('show');
        sheet.classList.remove('show');
    }
}

// ========== 战绩排行 ==========
async function openStatsModal() {
    const modal = tpl('tpl-stats');
    Modal.show(modal);
    $('#stats-close', modal).addEventListener('click', () => Modal.close());
    $('#stats-mask', modal).addEventListener('click', () => Modal.close());
    const body = $('#stats-body', modal);
    body.innerHTML = '<div class="loading">加载中…</div>';
    try {
        const data = await API.get('stats', 'overview', { code: State.currentRoom.code });
        body.innerHTML = '';
        const wrap = el('div', {});
        wrap.appendChild(el('h3', { class: 'section-title' }, `共 ${data.total_rounds} 局`));
        const table = el('table', { class: 'stats-table' });
        table.innerHTML = `<thead><tr>
                <th>#</th><th>玩家</th><th>总分</th><th>胜</th><th>负</th><th>胜率</th>
            </tr></thead>`;
        const tbody = el('tbody');
        data.players.forEach((p, i) => {
            const tr = el('tr', { class: State.currentRoom.player_id === p.id ? 'me' : '' });
            tr.appendChild(el('td', {}, String(i + 1)));
            tr.appendChild(el('td', {}, `${p.avatar} ${p.nickname}`));
            tr.appendChild(el('td', { class: `score ${scoreClass(p.total_score)}` }, fmtMoneySigned(p.total_score)));
            tr.appendChild(el('td', {}, String(p.win_count)));
            tr.appendChild(el('td', {}, String(p.lose_count)));
            tr.appendChild(el('td', {}, p.win_rate + '%'));
            tbody.appendChild(tr);
        });
        table.appendChild(tbody);
        wrap.appendChild(table);
        body.appendChild(wrap);
    } catch (e) {
        body.innerHTML = `<div class="empty-tip">${e.message}</div>`;
    }
}

// ========== 个人战绩 ==========
async function openPlayerStatsModal(playerId) {
    const modal = tpl('tpl-stats');
    Modal.show(modal);
    $('#stats-close', modal).addEventListener('click', () => Modal.close());
    $('#stats-mask', modal).addEventListener('click', () => Modal.close());
    const body = $('#stats-body', modal);
    body.innerHTML = '<div class="loading">加载中…</div>';
    try {
        const data = await API.get('stats', 'player', { code: State.currentRoom.code, player_id: playerId });
        body.innerHTML = '';
        const wrap = el('div', {});
        wrap.appendChild(el('h3', { class: 'section-title' }, `${data.player.avatar} ${data.player.nickname} 的战绩`));
        const sum = el('div', { class: 'settle-summary' });
        sum.appendChild(el('div', { class: 'settle-balance' }, [el('span', {}, '总分'), el('span', { class: `v ${scoreClass(data.player.total_score)}` }, fmtMoneySigned(data.player.total_score))]));
        sum.appendChild(el('div', { class: 'settle-balance' }, [el('span', {}, '胜/负'), el('span', { class: 'v' }, `${data.player.win_count} / ${data.player.lose_count}`)]));
        sum.appendChild(el('div', { class: 'settle-balance' }, [el('span', {}, '最大单局赢'), el('span', { class: 'v positive' }, fmtMoneySigned(data.player.max_win))]));
        sum.appendChild(el('div', { class: 'settle-balance' }, [el('span', {}, '最大单局输'), el('span', { class: 'v negative' }, fmtMoneySigned(data.player.max_lose))]));
        wrap.appendChild(sum);
        if (data.rounds.length === 0) {
            wrap.appendChild(el('div', { class: 'empty-tip' }, '暂无记录'));
        } else {
            data.rounds.forEach(r => {
                const item = el('div', { class: 'history-item' }, [
                    el('div', { class: 'h-top' }, [
                        el('span', { class: 'h-no' }, '#' + r.round_no),
                        el('span', { class: 'h-type' }, r.round_type === 'transfer' ? '转账' : '历史'),
                        el('span', { class: 'h-time' }, fmtTime(r.created_at)),
                    ]),
                    el('div', { class: 'h-deltas' }, [
                        el('span', { class: `h-delta ${scoreClass(r.delta)}` }, '本局 ' + fmtMoneySigned(r.delta)),
                    ]),
                    r.note ? el('div', { class: 'h-note' }, r.note) : null,
                ]);
                wrap.appendChild(item);
            });
        }
        body.appendChild(wrap);
    } catch (e) {
        body.innerHTML = `<div class="empty-tip">${e.message}</div>`;
    }
}

// ========== 历史记录 ==========
async function openHistoryModal() {
    const modal = tpl('tpl-history');
    Modal.show(modal);
    $('#history-close', modal).addEventListener('click', () => Modal.close());
    $('#history-mask', modal).addEventListener('click', () => Modal.close());
    const body = $('#history-body', modal);
    body.innerHTML = '<div class="loading">加载中…</div>';
    try {
        const data = await API.get('round', 'list', { code: State.currentRoom.code, size: 50 });
        body.innerHTML = '';
        if (data.list.length === 0) {
            body.appendChild(el('div', { class: 'empty-tip' }, '还没有任何记录'));
            return;
        }
        data.list.forEach(r => {
            const item = el('div', { class: 'history-item' });
            const top = el('div', { class: 'h-top' });
            top.appendChild(el('span', { class: 'h-no' }, '#' + r.round_no));
            top.appendChild(el('span', { class: 'h-type' }, r.round_type === 'transfer' ? '转账' : '历史'));
            top.appendChild(el('span', { class: 'h-time' }, fmtTime(r.created_at)));
            const canDel = State.currentRoom.is_owner || r.operator_id === State.currentRoom.player_id;
            if (canDel) {
                const del = el('button', { class: 'h-del', title: '删除' }, '×');
                del.addEventListener('click', async () => {
                    if (!await myConfirm(`确定删除第 ${r.round_no} 局?`)) return;
                    try {
                        await API.call('round', 'delete', {
                            code: State.currentRoom.code,
                            user_token: State.currentRoom.user_token,
                            round_id: r.id,
                        });
                        toast('已删除', 'success');
                        item.remove();
                        await triggerImmediatePoll();
                    } catch (e) { toast(e.message, 'error'); }
                });
                top.appendChild(del);
            }
            item.appendChild(top);
            const deltas = el('div', { class: 'h-deltas' });
            r.details.forEach(d => {
                deltas.appendChild(el('span', { class: `h-delta ${scoreClass(d.delta)}` }, `${d.nickname} ${fmtMoneySigned(d.delta)}`));
            });
            item.appendChild(deltas);
            if (r.note) item.appendChild(el('div', { class: 'h-note' }, '📝 ' + r.note));
            body.appendChild(item);
        });
    } catch (e) {
        body.innerHTML = `<div class="empty-tip">${e.message}</div>`;
    }
}

// ========== 结算 ==========
async function openSettleModal() {
    const modal = tpl('tpl-stats');
    const title = modal.querySelector('h2');
    if (title) title.textContent = '结算清单';
    Modal.show(modal);
    $('#stats-close', modal).addEventListener('click', () => Modal.close());
    $('#stats-mask', modal).addEventListener('click', () => Modal.close());
    const body = $('#stats-body', modal);
    body.innerHTML = '<div class="loading">计算中…</div>';
    try {
        const data = await API.get('stats', 'settle', { code: State.currentRoom.code });
        body.innerHTML = '';
        const wrap = el('div', {});
        const sum = el('div', { class: 'settle-summary' });
        sum.appendChild(el('div', { class: 'rule-section-title' }, '各玩家余额'));
        data.balances.forEach(b => {
            const row = el('div', { class: 'settle-balance' }, [
                el('span', {}, b.nickname),
                el('span', { class: `v ${scoreClass(b.balance)}` }, fmtMoneySigned(b.balance)),
            ]);
            sum.appendChild(row);
        });
        wrap.appendChild(sum);

        const trDiv = el('div', { class: 'settle-transfers' });
        trDiv.appendChild(el('h4', {}, '推荐转账(最小笔数)'));
        if (data.transfers.length === 0) {
            trDiv.appendChild(el('div', { class: 'empty-tip' }, '已经结清,无需转账'));
        } else {
            data.transfers.forEach(t => {
                const item = el('div', { class: 'transfer-item' }, [
                    el('span', {}, t.from_name),
                    el('span', { class: 'arrow' }, '→'),
                    el('span', {}, t.to_name),
                    el('span', { class: 'amount' }, fmtMoney(t.amount)),
                ]);
                trDiv.appendChild(item);
            });
        }
        wrap.appendChild(trDiv);
        body.appendChild(wrap);
    } catch (e) {
        body.innerHTML = `<div class="empty-tip">${e.message}</div>`;
    }
}

// ========== 导出 ==========
function doExport() {
    const code = State.currentRoom.code;
    const url = `${API_BASE}api/stats.php?action=export&code=${code}`;
    const a = el('a', { href: url, download: `mahjong_${code}.json` });
    document.body.appendChild(a);
    a.click();
    a.remove();
    toast('已导出 JSON', 'success');
}

// ========== 清零 ==========
async function doReset() {
    const ok = await myConfirm('确定清零所有分数和记录吗？（不可恢复）', true);
    if (!ok) return;
    try {
        await API.call('room', 'reset_score', {
            code: State.currentRoom.code,
            owner_token: State.currentRoom.owner_token,
        });
        toast('已清零', 'success');
        await fetchRoomInfo();
    } catch (e) { toast(e.message, 'error'); }
}

// ========== 重开房间 ==========
async function doReopen() {
    try {
        await API.call('room', 'reopen', {
            code: State.currentRoom.code,
            owner_token: State.currentRoom.owner_token,
        });
        toast('房间已重开', 'success');
        await fetchRoomInfo();
    } catch (e) { toast(e.message, 'error'); }
}

// ========== 留言板 ==========
let _msgLoading = false;
let _msgGen = 0;

View.messages = function(page = 1) {
    cleanupRoomListeners();
    _msgLoading = false;
    _msgGen++;
    const app = $('#app');
    app.classList.add('home-bg');
    app.classList.remove('room-bg');
    app.innerHTML = '';
    app.appendChild(tpl('tpl-messages'));

    const uKey = 'mahjong_home_user_v1';
    let homeUser = null;
    try { homeUser = JSON.parse(localStorage.getItem(uKey)); } catch (e) {}
    const defNick = (homeUser && homeUser.name && homeUser.name !== '帅逼') ? homeUser.name
        : (WX_PROFILE.nick || localStorage.getItem('mahjong_last_nick') || '');
    $('#msg-nick').value = defNick;

    const contentEl = $('#msg-content');
    const charCount = $('#msg-char-count');
    contentEl.addEventListener('input', () => {
        charCount.textContent = contentEl.value.length + '/500';
    });

    $('#msg-back').addEventListener('click', () => Router.go('/'));

    $('#msg-submit').addEventListener('click', async () => {
        const nick = $('#msg-nick').value.trim();
        const content = contentEl.value.trim();
        if (!nick) return toast('请填写昵称', 'error');
        if (nick.length < 2) return toast('昵称至少2个字符', 'error');
        if (!content) return toast('请输入留言内容', 'error');
        if (content.length < 3) return toast('留言内容至少3个字符', 'error');

        const btn = $('#msg-submit');
        btn.disabled = true;
        try {
            await API.call('message', 'create', {
                nickname: nick,
                content: content,
                user_token: getMsgToken(),
            });
            toast('发表成功', 'success');
            contentEl.value = '';
            charCount.textContent = '0/500';
            localStorage.setItem('mahjong_last_nick', nick);
            _msgLoading = false;
            _msgGen++;
            await loadMessages(1);
        } catch (e) {
            toast(e.message, 'error');
        } finally {
            btn.disabled = false;
        }
    });

    loadMessages(page);
};

async function loadMessages(page, append = false) {
    if (_msgLoading) return;
    const list = $('#msg-list');
    if (!list) return;
    _msgLoading = true;
    const gen = ++_msgGen;

    if (append) {
        const oldMore = list.querySelector('.msg-load-more');
        if (oldMore) oldMore.remove();
    } else {
        list.innerHTML = '<div class="loading">加载中…</div>';
    }

    try {
        const myToken = getMsgToken();
        const data = await API.get('message', 'list', { page, size: 30 });

        if (gen !== _msgGen) return;

        if (!append) {
            list.innerHTML = '';
        }

        if (data.list.length === 0 && !append) {
            list.innerHTML = `<div class="msg-empty">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                <div>还没有留言，来说点什么吧</div>
            </div>`;
            return;
        }

        const tokenSnapshot = myToken;

        data.list.forEach(msg => {
            const isOwner = tokenSnapshot && msg.token_prefix === tokenSnapshot.slice(0, 8);
            const item = el('div', { class: 'msg-item' });
            const header = el('div', { class: 'msg-item-header' }, [
                el('span', { class: 'msg-item-nick' }, msg.nickname),
                el('span', { class: 'msg-item-time' }, fmtTime(msg.created_at)),
            ]);
            item.appendChild(header);
            item.appendChild(el('div', { class: 'msg-item-body' }, msg.content));
            if (isOwner) {
                const delBtn = el('button', { class: 'msg-item-del' }, '×');
                delBtn.addEventListener('click', async () => {
                    if (!await myConfirm('确认删除这条留言吗？')) return;
                    try {
                        await API.call('message', 'delete', {
                            msg_id: msg.id,
                            user_token: tokenSnapshot,
                        });
                        toast('已删除', 'success');
                        item.remove();
                        const remaining = list.querySelectorAll('.msg-item');
                        if (remaining.length === 0) {
                            list.innerHTML = `<div class="msg-empty">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                                <div>还没有留言，来说点什么吧</div>
                            </div>`;
                        }
                    } catch (e) { toast(e.message, 'error'); }
                });
                item.appendChild(delBtn);
            }
            list.appendChild(item);
        });

        if (data.total > page * data.size) {
            const more = el('div', { class: 'msg-load-more' }, [
                el('button', { on: { click: () => loadMessages(page + 1, true) } }, '加载更多'),
            ]);
            list.appendChild(more);
        }
    } catch (e) {
        if (!append) {
            list.innerHTML = `<div class="msg-empty">${e.message}</div>`;
        } else {
            toast('加载失败: ' + e.message, 'error');
        }
    } finally {
        _msgLoading = false;
    }
}

// ========== 退出 ==========
async function doExit() {
    const ok = await myConfirm('确定退出当前房间吗？退出后可通过房间码重新加入。', false);
    if (!ok) return;
    if (State.pollTimer) { clearTimeout(State.pollTimer); State.pollTimer = null; }
    clearState();
    Router.go('/');
}

// ========== 启动 ==========
function init() {
    loadState();
    loadAppConfig().then(function() {
        Router.on(/^\/?$/, () => View.home());
        Router.on(/^\/room\/([A-Z0-9]+)\/?$/i, (code) => View.room(code.toUpperCase()));
        Router.on(/^\/messages\/?$/, () => View.messages());
        if (!location.hash) {
            if (State.currentRoom) {
                Router.go('/room/' + State.currentRoom.code);
            } else {
                Router.go('/');
            }
        } else {
            Router.dispatch();
        }
    });
}

document.addEventListener('DOMContentLoaded', init);
