/* Accessibility menu (he / en / ru / ar) and small accessibility repairs.
   Own code, no outside service: the choices stay in this browser only (localStorage "sm-a11y").
   The page classes (html.a11y-*) are set early by a small inline script in the head. */
(() => {
  if (window.__smA11y) return;
  window.__smA11y = true;
  const root = document.documentElement, KEY = "sm-a11y";
  const lang = (root.lang || "he").slice(0, 2);
  const T = ({
    he: { open: "פתיחת תפריט נגישות", title: "תפריט נגישות", close: "סגירת תפריט הנגישות", size: "גודל טקסט", plus: "הגדלת הטקסט", minus: "הקטנת הטקסט", reset: "איפוס ההגדרות", done: "ההגדרות אופסו", link: "הצהרת נגישות", win: " (נפתח בחלון חדש)",
      dark: "ניגודיות כהה", light: "ניגודיות בהירה", gray: "גווני אפור", links: "הדגשת קישורים", heads: "הדגשת כותרות", font: "גופן קריא", space: "ריווח טקסט", still: "עצירת אנימציות", cursor: "סמן גדול", guide: "סרגל קריאה" },
    en: { open: "Open the accessibility menu", title: "Accessibility menu", close: "Close the accessibility menu", size: "Text size", plus: "Increase text size", minus: "Decrease text size", reset: "Reset settings", done: "Settings were reset", link: "Accessibility statement (Hebrew)", win: " (opens in a new window)",
      dark: "Dark contrast", light: "Light contrast", gray: "Grayscale", links: "Highlight links", heads: "Highlight headings", font: "Readable font", space: "Text spacing", still: "Stop animations", cursor: "Large cursor", guide: "Reading guide" },
    ru: { open: "Открыть меню доступности", title: "Меню доступности", close: "Закрыть меню доступности", size: "Размер текста", plus: "Увеличить текст", minus: "Уменьшить текст", reset: "Сбросить настройки", done: "Настройки сброшены", link: "Заявление о доступности (иврит)", win: " (откроется в новом окне)",
      dark: "Тёмный контраст", light: "Светлый контраст", gray: "Оттенки серого", links: "Выделить ссылки", heads: "Выделить заголовки", font: "Читаемый шрифт", space: "Интервалы в тексте", still: "Остановить анимацию", cursor: "Большой курсор", guide: "Линейка для чтения" },
    ar: { open: "فتح قائمة إمكانية الوصول", title: "قائمة إمكانية الوصول", close: "إغلاق قائمة إمكانية الوصول", size: "حجم النص", plus: "تكبير النص", minus: "تصغير النص", reset: "إعادة الضبط", done: "تمت إعادة الضبط", link: "بيان إمكانية الوصول (بالعبرية)", win: " (يفتح في نافذة جديدة)",
      dark: "تباين داكن", light: "تباين فاتح", gray: "تدرج رمادي", links: "إبراز الروابط", heads: "إبراز العناوين", font: "خط واضح", space: "تباعد النص", still: "إيقاف الحركة", cursor: "مؤشر كبير", guide: "مسطرة قراءة" },
  })[lang] || null;
  if (!T) return;
  const OPTS = ["dark", "light", "gray", "links", "heads", "font", "space", "still", "cursor", "guide"];
  const STEPS = [100, 115, 130, 150, 175, 200];

  let st = {};
  try { st = JSON.parse(localStorage.getItem(KEY)) || {}; } catch (e) {}
  const save = () => { try { localStorage.setItem(KEY, JSON.stringify(st)); } catch (e) {} };

  /* ---------- Repairs ---------- */
  // links that open a new window say so
  document.querySelectorAll('a[target="_blank"]').forEach((a) => {
    const said = /חלון|window|окн|نافذة/;
    const label = a.getAttribute("aria-label");
    if (label) { if (!said.test(label)) a.setAttribute("aria-label", label + T.win); return; }
    if (said.test(a.textContent)) return;
    const s = document.createElement("span");
    s.className = "sm-a11y-sr"; s.textContent = T.win;
    a.appendChild(s);
  });
  // "more information" buttons get the name of their topic
  document.querySelectorAll('[role="tabpanel"] a.btn').forEach((a) => {
    const h = a.closest('[role="tabpanel"]').querySelector("h2, h3, h4");
    if (h && a.textContent.trim() === "למידע נוסף") a.setAttribute("aria-label", "למידע נוסף על " + h.textContent.trim());
  });

  /* ---------- Text size: every text element grows from its own size ---------- */
  const SKIP = ".sm-a11y, script, style, noscript, svg, video";
  let sized = [];
  function unsize() { sized.forEach(([el, old]) => { el.style.fontSize = old; }); sized = []; }
  function applySize() {
    unsize();
    const k = (st.size || 100) / 100;
    root.classList.toggle("a11y-big", k > 1);
    if (k === 1) { dispatchEvent(new Event("resize")); return; }
    const todo = [];
    document.body.querySelectorAll("*").forEach((el) => {
      if (el.closest(SKIP)) return;
      const own = [...el.childNodes].some((n) => n.nodeType === 3 && n.data.trim()) || el.matches("input, select, textarea, button, .sm-team__win");
      if (!own) return;
      const px = parseFloat(getComputedStyle(el).fontSize);
      // the bars at the top and bottom of the screen have little room, and big headings need less growth
      let f = el.closest(".sm-header, .sm-topbar, .sm-istrip") ? Math.min(k, 1.15) : px >= 36 ? 1 + (k - 1) * 0.35 : px >= 26 ? 1 + (k - 1) * 0.6 : k;
      todo.push([el, px * f]);
    });
    todo.forEach(([el, px]) => { sized.push([el, el.style.fontSize]); el.style.setProperty("font-size", px.toFixed(1) + "px", "important"); });
    busy = true; dispatchEvent(new Event("resize")); busy = false; // carousels measure their cards again
  }
  let busy = false, wide = innerWidth, rt = 0;
  addEventListener("resize", () => {
    if (busy || innerWidth === wide) return;
    wide = innerWidth; clearTimeout(rt);
    if ((st.size || 100) > 100) rt = setTimeout(applySize, 200);
  });

  /* ---------- Reading guide ---------- */
  const guide = document.createElement("div");
  guide.className = "sm-a11y-guide"; guide.setAttribute("aria-hidden", "true"); guide.hidden = true;
  const moveGuide = (e) => { guide.style.transform = `translateY(${e.clientY}px)`; };

  function applyClasses() {
    OPTS.forEach((o) => root.classList.toggle("a11y-" + o, !!st[o]));
    guide.hidden = !st.guide;
    removeEventListener("pointermove", moveGuide);
    if (st.guide) addEventListener("pointermove", moveGuide, { passive: true });
  }

  /* ---------- The menu ---------- */
  const ICON = '<svg aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="16" cy="4" r="1"/><path d="m18 19 1-7-6 1"/><path d="m5 8 3-3 5.5 3-2.36 3.5"/><path d="M4.24 14.5a5 5 0 0 0 6.88 6"/><path d="M13.76 17.5a5 5 0 0 0-6.88-6"/></svg>';
  const X = '<svg aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>';
  const foot = document.querySelector('a[href*="accessibility"]');
  const box = document.createElement("div");
  box.className = "sm-a11y";
  box.setAttribute("role", "region");
  box.setAttribute("aria-label", T.title);
  box.innerHTML = `
    <button type="button" class="sm-a11y__btn" aria-expanded="false" aria-controls="sm-a11y-panel" aria-label="${T.open}">${ICON}</button>
    <div class="sm-a11y__panel" id="sm-a11y-panel" role="dialog" aria-labelledby="sm-a11y-title" hidden>
      <div class="sm-a11y__head"><p class="sm-a11y__title" id="sm-a11y-title">${T.title}</p><button type="button" class="sm-a11y__x" aria-label="${T.close}">${X}</button></div>
      <div class="sm-a11y__size" role="group" aria-label="${T.size}">
        <span aria-hidden="true">${T.size}</span>
        <button type="button" data-step="-1" aria-label="${T.minus}">&minus;</button>
        <output class="sm-a11y__val" aria-live="polite" dir="ltr"></output>
        <button type="button" data-step="1" aria-label="${T.plus}">+</button>
      </div>
      <div class="sm-a11y__grid">${OPTS.map((o) => `<button type="button" data-opt="${o}" aria-pressed="false">${T[o]}</button>`).join("")}</div>
      <button type="button" class="sm-a11y__reset">${T.reset}</button>
      <a class="sm-a11y__link" href="${foot ? foot.getAttribute("href") : "/accessibility/"}">${T.link}</a>
      <p class="sm-a11y-sr" role="status"></p>
    </div>`;
  const $ = (s) => box.querySelector(s);
  const btn = $(".sm-a11y__btn"), panel = $(".sm-a11y__panel"), val = $(".sm-a11y__val"), say = $('[role="status"]');

  function paint() {
    const size = st.size || 100;
    val.textContent = size + "%";
    $('[data-step="-1"]').setAttribute("aria-disabled", String(size === STEPS[0]));
    $('[data-step="1"]').setAttribute("aria-disabled", String(size === STEPS.at(-1)));
    box.querySelectorAll("[data-opt]").forEach((b) => b.setAttribute("aria-pressed", String(!!st[b.dataset.opt])));
  }
  function toggle(open, back = true) {
    panel.hidden = !open;
    btn.setAttribute("aria-expanded", String(open));
    if (open) $(".sm-a11y__x").focus(); else if (back) btn.focus();
  }
  btn.addEventListener("click", () => toggle(panel.hidden));
  $(".sm-a11y__x").addEventListener("click", () => toggle(false));
  box.addEventListener("keydown", (e) => { if (e.key === "Escape" && !panel.hidden) { e.stopPropagation(); toggle(false); } });
  document.addEventListener("pointerdown", (e) => { if (!panel.hidden && !box.contains(e.target)) toggle(false, false); });
  // leaving the panel with the Tab key closes it, so it never covers the focused element
  box.addEventListener("focusout", (e) => { if (!panel.hidden && e.relatedTarget && !box.contains(e.relatedTarget)) toggle(false, false); });

  box.addEventListener("click", (e) => {
    const b = e.target.closest("button");
    if (!b) return;
    if (b.dataset.step) {
      const i = STEPS.indexOf(st.size || 100) + Number(b.dataset.step);
      if (i < 0 || i >= STEPS.length) return;
      st.size = STEPS[i]; save(); applySize(); paint();
    } else if (b.dataset.opt) {
      const o = b.dataset.opt;
      st[o] = !st[o];
      if (o === "dark" && st.dark) st.light = false;
      if (o === "light" && st.light) st.dark = false;
      save(); applyClasses(); if (st.size > 100) applySize(); paint();
    } else if (b.classList.contains("sm-a11y__reset")) {
      st = {}; save(); applyClasses(); applySize(); paint();
      say.textContent = ""; setTimeout(() => { say.textContent = T.done; }, 50);
    }
  });

  applyClasses();
  // first in the page, so the keyboard and screen readers reach it at once (then the skip link)
  document.body.insertBefore(box, document.body.firstChild);
  document.body.appendChild(guide);
  paint();
  if (st.size > 100) (document.fonts ? document.fonts.ready : Promise.resolve()).then(applySize);
})();
