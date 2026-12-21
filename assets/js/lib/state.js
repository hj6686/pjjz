/* ============================================
   牌局记账 - 状态管理 & 轮询配置
   依赖: 无
   ============================================ */
'use strict';

const STORAGE_KEY = 'mahjong_score_state_v1';

const State = {
    currentRoom: null,   // {code, user_token, player_id, owner_token, is_owner, nickname}
    roomData: null,      // 轮询拿到的最新数据
    pollTimer: null,
    lastSeenRound: 0,
    failStreak: 0,       // 连续失败计数
    // 自适应轮询
    _pollActive: false,      // 是否正在轮询
    _pollPending: false,     // 当前是否有请求进行中
    _pollFastUntil: 0,       // 快速轮询截止时间戳(ms)
    _lastActivityTime: 0,    // 上次检测到房间活动的时间
};

// 轮询间隔配置(毫秒)
const POLL_FAST  = 2000;   // 快速: 转账后 / 有活动时
const POLL_SLOW  = 8000;   // 慢速: 房间空闲
const POLL_FAST_DURATION = 15000;  // 快速模式持续 15 秒后降级
const POLL_ACTIVITY_THRESHOLD = 30000; // 30 秒内有活动视为活跃

function saveState() {
    try {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(State.currentRoom));
    } catch (e) {}
}

function loadState() {
    try {
        const s = localStorage.getItem(STORAGE_KEY);
        if (s) State.currentRoom = JSON.parse(s);
    } catch (e) {}
}

function clearState() {
    State.currentRoom = null;
    try { localStorage.removeItem(STORAGE_KEY); } catch (e) {}
}
