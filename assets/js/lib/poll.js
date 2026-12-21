/* ============================================
   牌局记账 - 轮询系统 & 网络监听
   依赖: core.js, api.js, state.js
   ============================================ */
'use strict';

// ---------- 网络监听 ----------
let reconnectBannerEl = null;

function onNetworkOnline() {
    if (reconnectBannerEl) { reconnectBannerEl.remove(); reconnectBannerEl = null; }
    toast('网络恢复,正在同步…', 'success', 1500);
    if (State.currentRoom) triggerImmediatePoll();
}

function onNetworkOffline() {
    if (!reconnectBannerEl) {
        reconnectBannerEl = el('div', {
            class: 'reconnect-banner',
        }, '⚠️ 网络已断开,等待恢复…');
        document.body.appendChild(reconnectBannerEl);
    }
}

function onVisibilityChange() {
    if (document.visibilityState === 'visible' && State.currentRoom && State.roomData) {
        // 切回前台: 立刻全量拉取 + 重启轮询
        State._pollActive = true;
        State._pollFastUntil = Date.now() + POLL_FAST_DURATION;
        doPoll();
        scheduleNextPoll();
    } else if (document.visibilityState === 'hidden') {
        // 切后台: 暂停轮询, 省电省流量
        State._pollActive = false;
        if (State.pollTimer) { clearTimeout(State.pollTimer); State.pollTimer = null; }
    }
}

// ---------- 轮询生命周期 ----------
function cleanupRoomListeners() {
    stopAdaptivePoll();
    document.removeEventListener('visibilitychange', onVisibilityChange);
    window.removeEventListener('online', onNetworkOnline);
    window.removeEventListener('offline', onNetworkOffline);
    State.failStreak = 0;
}

function fetchRoomInfo() {
    return API.get('room', 'info', { code: State.currentRoom.code }).then(function(data) {
        State.roomData = data;
        State.lastSeenRound = data.current_round || 0;
        State.failStreak = 0;
        renderRoom(data);
    }).catch(function(e) {
        State.failStreak = (State.failStreak || 0) + 1;
        handleFetchError(e, '加载房间失败');
    });
}

// ========== 自适应轮询控制器 ==========
// 取代固定 3s setInterval, 根据房间活跃度动态调整频率
//   - 有转账/新局 → 快速模式(2s), 持续 15s 后降级
//   - 空闲中 → 慢速模式(8s)
//   - 切后台 → 停止轮询, 省电省流量

function startAdaptivePoll() {
    State._pollActive = true;
    State._pollFastUntil = Date.now() + POLL_FAST_DURATION;
    scheduleNextPoll();
}

function stopAdaptivePoll() {
    State._pollActive = false;
    if (State.pollTimer) { clearTimeout(State.pollTimer); State.pollTimer = null; }
}

function _nextPollDelay() {
    if (Date.now() < State._pollFastUntil) return POLL_FAST;
    if (State._lastActivityTime && (Date.now() - State._lastActivityTime) < POLL_ACTIVITY_THRESHOLD) {
        return POLL_FAST;
    }
    return POLL_SLOW;
}

function scheduleNextPoll() {
    if (!State._pollActive) return;
    if (State.pollTimer) clearTimeout(State.pollTimer);
    State.pollTimer = setTimeout(function() {
        State.pollTimer = null;
        if (State._pollActive) {
            doPoll();
            scheduleNextPoll();
        }
    }, _nextPollDelay());
}

function doPoll() {
    if (State._pollPending) return Promise.resolve();
    State._pollPending = true;
    return pollRoom().finally(function() {
        State._pollPending = false;
    });
}

function triggerImmediatePoll() {
    if (!State._pollActive) return Promise.resolve();
    State._pollFastUntil = Date.now() + POLL_FAST_DURATION;
    scheduleNextPoll();
    return doPoll();
}

async function pollRoom() {
    try {
        const data = await API.get('room', 'poll', {
            code: State.currentRoom.code,
            since: State.lastSeenRound,
            user_token: State.currentRoom.user_token,
        });
        // 合并: 玩家列表总是替换
        State.roomData.players = data.players;
        State.roomData.current_round = data.current_round;
        if (data.new_rounds && data.new_rounds.length > 0) {
            // 标记房间有活动, 维持快速轮询
            State._lastActivityTime = Date.now();
            State._pollFastUntil = Date.now() + POLL_FAST_DURATION;
            State.roomData.recent_rounds = [].concat(data.new_rounds.reverse()).concat(State.roomData.recent_rounds || []).slice(0, 20);
            State.lastSeenRound = Math.max(State.lastSeenRound, Math.max.apply(null, data.new_rounds.map(function(r) { return r.round_no; })));

            const myId = State.currentRoom.player_id;
            let receivedUnits = 0;
            let fromNick = '';
            let hasTransfer = false;
            data.new_rounds.forEach(function(r) {
                if (r.round_type === 'transfer') hasTransfer = true;
                if (r.round_type === 'transfer' && r.details) {
                    r.details.forEach(function(d) {
                        if (d.player_id === myId) {
                            if (d.delta > 0) {
                                receivedUnits += d.delta;
                                const payer = r.details.find(function(dd) { return dd.player_id !== myId && dd.delta < 0; });
                                if (payer) {
                                    const p = (data.players || []).find(function(pp) { return pp.id === payer.player_id; });
                                    fromNick = p ? p.nickname : '';
                                }
                            }
                        }
                    });
                }
            });

            if (receivedUnits > 0) {
                const ba = baseAmount();
                const money = receivedUnits * ba;
                const who = fromNick ? '来自 ' + fromNick : '';
                toast('💰 收到转账' + who + ' ' + money + ' 元', 'success', 2500);
                playReceiveSound();
            } else if (!hasTransfer) {
                toast('新一局: #' + data.new_rounds[0].round_no, 'info', 1500);
            }
        }
        if (data.status === 0) {
            toast('房间已关闭', 'error');
        }
        renderRoom(State.roomData);
        State.failStreak = 0;
    } catch (e) {
        State.failStreak = (State.failStreak || 0) + 1;
        if (e.message && (e.message.includes('不在') || e.message.includes('房间已关闭'))) {
            toast(e.message.includes('房间已关闭') ? '房间已关闭' : '你已被移出房间', 'error');
            cleanupRoomListeners();
            clearState();
            setTimeout(function() { Router.go('/'); }, 1500);
            return;
        }
        if (State.failStreak === 3) {
            toast('同步异常,正在重试…', 'error', 2000);
        } else if (State.failStreak > 10) {
            toast('网络持续异常,请检查后刷新', 'error', 3000);
        }
        console.warn('poll err', e);
    }
}

function handleFetchError(e, prefix) {
    if (State.failStreak === 1) {
        toast(prefix + ': ' + e.message, 'error', 2500);
    }
}
