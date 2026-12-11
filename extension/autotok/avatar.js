// Content script (isolated world) on every https://www.tiktok.com/* page, TikTok Studio included (v1.4.5).
// Reads the signed-in channel's avatar from the page header (the picture the owner sees top right) and hands the
// URL to the service worker, which sends it with the next hello. The old way (service worker fetching the profile
// API / HTML) is blocked by TikTok's request signing, so the avatar never arrived. Passive: no clicks, no requests.
(function () {
  'use strict';
  const CDN = /^https:\/\/[a-z0-9.-]*(tiktokcdn(-us)?|ibyteimg|byteimg|tiktokw|ttwstatic)\.(com|us)\//i;

  // cands: [{ src, cls, alt, top, w, h, own }]. Returns the best own-avatar URL or ''.
  // Own avatar = a CDN image in an "avatar" element sitting in the page header (top 160 px), roughly square, 20-200 px,
  // AND provably the signed-in account's (own === true: on TikTok Studio, or inside a link to /@<own username> or the
  // nav profile element). Other people's avatars (live hosts, video authors, comments, followers) are never accepted (v1.4.17).
  function pickAvatar(cands) {
    let best = null, bestScore = 0;
    for (const c of cands || []) {
      if (!c || c.own !== true || typeof c.src !== 'string' || c.src.length > 1900 || !CDN.test(c.src)) continue;
      if (!(c.w >= 20 && c.w <= 200 && c.h >= 20 && c.h <= 200) || Math.abs(c.w - c.h) > 6) continue;
      if (!(c.top >= 0 && c.top < 160)) continue;
      const avatarish = /avatar/i.test(c.cls || '') || /avatar/i.test(c.src) || /avatar|profile|account/i.test(c.alt || '');
      if (!avatarish) continue;
      let score = 10 - c.top / 20;
      if (/avatar/i.test(c.src)) score += 3;
      if (c.w >= 28) score += 1;
      if (score > bestScore) { best = c; bestScore = score; }
    }
    return best ? best.src : '';
  }
  if (typeof globalThis !== 'undefined') globalThis.__autotokPickAvatar = pickAvatar;

  // v1.4.19: on a public profile page (/@name) the page's own embedded JSON holds the avatar. Returns the CDN URL only when the
  // profile's uniqueId equals `username`, else ''. The service worker opens such a tab (inactive) for channels the app wants an
  // avatar for: a real tab passes TikTok's bot check, which the service worker's own fetch does not.
  function profileAvatarFrom(jsonText, username) {
    try {
      const scope = JSON.parse(jsonText).__DEFAULT_SCOPE__;
      const u = scope && scope['webapp.user-detail'] && scope['webapp.user-detail'].userInfo && scope['webapp.user-detail'].userInfo.user;
      if (!u || String(u.uniqueId || '').toLowerCase() !== String(username).toLowerCase()) return '';
      const url = u.avatarLarger || u.avatarMedium || u.avatarThumb || '';
      return typeof url === 'string' && url.length < 1900 && CDN.test(url) ? url : '';
    } catch (_) { return ''; }
  }
  if (typeof globalThis !== 'undefined') globalThis.__autotokProfileAvatarFrom = profileAvatarFrom;
  if (typeof document === 'undefined' || typeof chrome === 'undefined' || !chrome.runtime || !chrome.runtime.sendMessage) return;
  if (window.top !== window || window.__autotokAvatar) return;
  window.__autotokAvatar = true;

  function clsChain(el) {
    let s = '';
    for (let i = 0, e = el; e && i < 4; i++, e = e.parentElement) s += ' ' + (typeof e.className === 'string' ? e.className : '') + ' ' + (e.getAttribute && e.getAttribute('data-e2e') || '');
    return s;
  }
  const studio = /^\/tiktokstudio(\/|$)/.test(location.pathname);
  const NAV_OWN = /^(profile-icon|nav-profile|nav-user|user-menu)/i;
  // Is this element the signed-in account's own? Studio header = owner; elsewhere only inside <a href="/@own"> or the own-profile nav element.
  function isOwn(el, ownUser) {
    if (studio) return true;
    if (!ownUser) return false;
    for (let i = 0, e = el; e && i < 6; i++, e = e.parentElement) {
      const href = e.tagName === 'A' ? (e.getAttribute('href') || '') : '';
      const m = /^(?:https:\/\/www\.tiktok\.com)?\/@([^/?#]+)/i.exec(href);
      if (m && decodeURIComponent(m[1]).toLowerCase() === ownUser) return true;
      if (NAV_OWN.test(e.getAttribute && e.getAttribute('data-e2e') || '')) return true;
    }
    return false;
  }
  function collect(ownUser) {
    const out = [];
    for (const img of document.images) {
      const r = img.getBoundingClientRect();
      out.push({ src: img.currentSrc || img.src, cls: clsChain(img), alt: img.alt || '', top: r.top, w: r.width, h: r.height, own: isOwn(img, ownUser) });
    }
    for (const el of document.querySelectorAll('[class*="vatar"]')) {   // avatars drawn as CSS background
      const m = /url\(["']?([^"')]+)["']?\)/.exec(getComputedStyle(el).backgroundImage || '');
      if (!m) continue;
      const r = el.getBoundingClientRect();
      out.push({ src: m[1], cls: clsChain(el), alt: '', top: r.top, w: r.width, h: r.height, own: isOwn(el, ownUser) });
    }
    return out;
  }

  const prof = /^\/@([A-Za-z0-9_.\-]{1,128})\/?$/.exec(location.pathname);
  if (prof) {   // polls ~30 s: the page may first show TikTok's bot check, then reload with the real profile
    let n = 0;
    const look = () => {
      const el = document.getElementById('__UNIVERSAL_DATA_FOR_REWIND__');
      const url = el ? profileAvatarFrom(el.textContent, prof[1]) : '';
      if (url) chrome.runtime.sendMessage({ type: 'profileAvatar', username: prof[1], url }).catch(() => {});
      else if (++n < 20) setTimeout(look, 1500);
    };
    look();
  }

  let lastSent = '', timer = null, tries = 0;
  async function scan() {
    timer = null;
    let url = '', user = '';
    try {
      user = String((await chrome.storage.local.get('account')).account || '').toLowerCase();   // own username, stored by the SW at hello
      if (user || studio) url = pickAvatar(collect(user));
    } catch (_) { /* ignore */ }
    if (url && url !== lastSent) {
      lastSent = url;
      chrome.runtime.sendMessage({ type: 'avatarSeen', url, username: user, where: location.pathname.slice(0, 60) }).catch(() => {});
    }
    // Studio renders the header late: keep looking for ~2 minutes after load, then rely on DOM mutations (throttled).
    if (!url && ++tries < 24) timer = setTimeout(scan, 5000);
  }
  function later(ms) { if (!timer) timer = setTimeout(scan, ms); }
  later(1500);
  try { new MutationObserver(() => { if (!lastSent) later(1500); }).observe(document.documentElement, { childList: true, subtree: true }); } catch (_) { /* ignore */ }
})();
