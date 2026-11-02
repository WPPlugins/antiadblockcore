/* AntiAdBlock Core: settings page behaviour (vanilla, no libraries). */
(function () {
	"use strict";
	var cfg = window.AABC || {};
	var i18n = cfg.i18n || {};
	var flash = document.getElementById("aabc-flash");

	function showFlash(kind, text) {
		if (!flash) {
			return;
		}
		flash.className = flash.classList.contains("aabc-flash") || flash.getAttribute("data-dash") ? "aabc-flash aabc-flash--" + kind : "notice notice-" + kind;
		if (flash.classList.contains("aabc-flash")) { flash.setAttribute("data-dash", "1"); }
		var p = flash.querySelector("p");
		p.textContent = "";
		flash.hidden = false;
		window.setTimeout(function () { p.textContent = text; }, 50);
		flash.scrollIntoView({ block: "nearest" });
	}

	// timeoutMs (optional): give up waiting after that long (the request is aborted; the server may still finish it).
	function rest(path, body, timeoutMs) {
		var opts = {
			method: "POST",
			credentials: "same-origin",
			headers: { "Content-Type": "application/json", "X-WP-Nonce": cfg.nonce },
			body: JSON.stringify(body || {})
		};
		if (timeoutMs && window.AbortController) {
			var ctrl = new AbortController();
			opts.signal = ctrl.signal;
			window.setTimeout(function () { ctrl.abort(); }, timeoutMs);
		}
		return fetch(cfg.restUrl + path, opts).then(function (r) {
			return r.json().then(function (d) { return { status: r.status, data: d || {} }; },
				function () { return { status: r.status, data: {} }; });
		});
	}

	// Reloads keep the tab in use (the page opens on it again if the reload comes within two minutes of this stamp),
	// unless an action has just chosen another one (a delivery change lands on Configuration).
	function reloadPage() {
		try {
			var t = document.querySelector("[data-aabc-tab][aria-selected='true']");
			var prev = (window.sessionStorage.getItem("aabc-tab") || "").split("|");
			if (t && Date.now() - (parseInt(prev[1], 10) || 0) > 3000) {
				window.sessionStorage.setItem("aabc-tab", t.getAttribute("data-aabc-tab") + "|" + Date.now());
			}
		} catch (err) { /* private mode */ }
		window.location.reload();
	}

	function reloadSoon(ms) {
		window.setTimeout(reloadPage, ms);
	}

	// Notification notice: opening it (a new tab to the dashboard, which marks it read) closes it here and tells the
	// plugin, so the 5-minute status cache does not bring it back.
	Array.prototype.forEach.call(document.querySelectorAll("[data-aabc-notice-open]"), function (a) {
		a.addEventListener("click", function () {
			var box = a.closest("[data-aabc-notice]");
			rest("notice-seen", { id: a.getAttribute("data-aabc-notice-open") }).catch(function () { /* best-effort */ });
			if (box) {
				box.classList.add("is-leaving");
				window.setTimeout(function () {
					box.hidden = true;
					// Focus would stay on a hidden button: back to the tab in use.
					var tab = document.querySelector("[data-aabc-tab][aria-selected='true']") || document.querySelector("[data-aabc-tab]");
					if (tab && document.activeElement === a) { tab.focus({ preventScroll: true }); }
				}, 380);
			}
		});
	});

	// Action buttons: start, cancel, verify, check, pagecheck, delivery, max, disconnect.
	// Maximum detection waits for the service to call this WordPress back (turning on runs the check too): up to about
	// two minutes in the worst case, so its request gets a long timeout of its own.
	var MAX_TIMEOUT = 180000;
	Array.prototype.forEach.call(document.querySelectorAll("[data-aabc-action]"), function (btn) {
		btn.addEventListener("click", function (e) {
			e.preventDefault();
			var action = btn.getAttribute("data-aabc-action");
			var confirmText = btn.getAttribute("data-aabc-confirm");
			if (action === "disconnect") {
				confirmText = i18n.confirmDisconnect || "Disconnect?";
			}
			if (confirmText && !window.confirm(confirmText)) {
				return;
			}
			// A delivery change lands on the first-party steps, which live in Configuration.
			if (action === "delivery") {
				try { window.sessionStorage.setItem("aabc-tab", "settings|" + Date.now()); } catch (err) { /* private mode */ }
			}
			var body = {};
			try {
				body = JSON.parse(btn.getAttribute("data-aabc-body") || "{}");
			} catch (err) {
				body = {};
			}
			var labelHtml = btn.innerHTML;
			btn.disabled = true;
			btn.classList.add("is-busy");
			var busyText = btn.getAttribute("data-aabc-busy") || i18n.working || "Working…";
			var span = btn.classList.contains("aabc-lqbtn") ? btn.querySelector("span:not(.aabc-lqbtn__line)") : null;
			if (span) { span.textContent = busyText; } else { btn.textContent = busyText; }
			var restore = function () {
				btn.disabled = false;
				btn.classList.remove("is-busy");
				btn.innerHTML = labelHtml;
			};
			// Connect: open the approval tab right now, inside the click (a tab
			// opened after the request returns would be blocked as a pop-up).
			var tab = null;
			if (action === "start") {
				try {
					tab = window.open("", "_blank");
					if (tab) {
						tab.opener = null;
						tab.document.title = "AntiAdBlock Core";
						tab.document.body.style.cssText = "font:16px -apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;color:#50575e;display:flex;align-items:center;justify-content:center;height:90vh;margin:0";
						tab.document.body.textContent = i18n.openingTab || "Opening AntiAdBlock Core…";
					}
				} catch (err) {
					tab = null;
				}
			}
			rest(action, body, action === "max" ? MAX_TIMEOUT : 0).then(function (res) {
				var d = res.data;
				if (action === "start") {
					if (d && d.ok && d.pending && d.pending.verify_url) {
						if (tab) { tab.location.href = d.pending.verify_url; }
						reloadPage();
						return;
					}
					if (tab) { tab.close(); }
				}
				if (d && d.stay && d.message) {
					showFlash(d.ok ? "success" : "warning", d.message);
					restore();
					// A Maximum detection failure explains what to do: leave time to read it before the page repaints.
					if (d.ok !== undefined) { reloadSoon(action === "max" && !d.ok ? 7000 : 2200); }
					return;
				}
				if (action === "verify" && d && d.ok === false && d.message) {
					showFlash("warning", d.message);
					restore();
					reloadSoon(2500);
					return;
				}
				if ((d && d.ok === false && d.message) || res.status >= 400) {
					showFlash("error", (d && d.message) || i18n.networkError || "Error");
					restore();
					return;
				}
				reloadPage();
			}, function (err) {
				if (tab) { tab.close(); }
				// Gave up waiting for Maximum detection: it may still have gone through, so repaint with the latest status.
				if (action === "max" && err && err.name === "AbortError") {
					showFlash("warning", i18n.slowAnswer || i18n.networkError || "Network error");
					restore();
					reloadSoon(5000);
					return;
				}
				showFlash("error", i18n.networkError || "Network error");
				restore();
			});
		});
	});

	// Protection switch.
	Array.prototype.forEach.call(document.querySelectorAll('[data-aabc-switch="protection"]'), function (input) {
		input.addEventListener("change", function () {
			var on = input.checked;
			if (!on && !window.confirm(i18n.confirmOff || "Turn protection off?")) {
				input.checked = true;
				return;
			}
			input.disabled = true;
			rest("protection", { on: on }).then(function (res) {
				if (res.data && res.data.ok) {
					reloadPage();
					return;
				}
				input.checked = !on;
				input.disabled = false;
				showFlash("error", i18n.networkError || "Error");
			}, function () {
				input.checked = !on;
				input.disabled = false;
				showFlash("error", i18n.networkError || "Error");
			});
		});
	});

	// Count-up of the cycle usage, as the dashboard's CountUp: from 0 to the figure in about a second, then the exact text
	// PHP printed (its thousands separator). Still with reduced motion.
	(function () {
		var reduce = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches;
		if (reduce || !window.requestAnimationFrame) { return; }
		var lang = document.documentElement.lang || undefined;
		var nf;
		try { nf = new Intl.NumberFormat(lang, { useGrouping: "always" }); } catch (err) { nf = new Intl.NumberFormat(lang); }
		Array.prototype.forEach.call(document.querySelectorAll("[data-aabc-count]"), function (el) {
			var to = parseInt(el.getAttribute("data-aabc-count"), 10) || 0;
			var final = el.textContent;
			if (to <= 0) { return; }
			var t0 = null;
			var dur = 1100;
			var step = function (t) {
				if (t0 === null) { t0 = t; }
				var k = Math.min(1, (t - t0) / dur);
				var eased = 1 - Math.pow(1 - k, 3);
				el.textContent = k < 1 ? nf.format(Math.round(to * eased)) : final;
				if (k < 1) { window.requestAnimationFrame(step); }
			};
			el.textContent = nf.format(0);
			window.requestAnimationFrame(step);
		});
	})();

	// Insertion: the code to paste shows up under the choices as soon as Manual is picked.
	var manualBox = document.getElementById("aabc-manual-code");
	Array.prototype.forEach.call(document.querySelectorAll('input[name="insertion"]'), function (r) {
		r.addEventListener("change", function () {
			if (!manualBox) { return; }
			var on = r.checked && r.value === "manual";
			if (r.checked) { manualBox.hidden = !on; }
			if (on && manualBox.scrollIntoView) { manualBox.scrollIntoView({ block: "nearest", behavior: "smooth" }); }
		});
	});

	// Help "?": one open at a time; a click elsewhere or Escape closes it.
	var helps = Array.prototype.slice.call(document.querySelectorAll("details.aabc-help"));
	helps.forEach(function (h) {
		h.addEventListener("toggle", function () {
			if (h.open) { helps.forEach(function (o) { if (o !== h) { o.open = false; } }); }
		});
	});
	document.addEventListener("click", function (e) {
		helps.forEach(function (h) { if (h.open && !h.contains(e.target)) { h.open = false; } });
	});
	document.addEventListener("keydown", function (e) {
		if (e.key === "Escape") { helps.forEach(function (h) { h.open = false; }); }
	});

	// Activity chart: the day under the pointer (cursor, dots and the glass tooltip) and the two series as toggles.
	Array.prototype.forEach.call(document.querySelectorAll("[data-aabc-chart]"), function (chart) {
		var data;
		try { data = JSON.parse(chart.getAttribute("data-aabc-chart")); } catch (err) { return; }
		var days = data.days || [];
		var n = days.length;
		var canvas = chart.querySelector(".aabc-chart__canvas");
		if (!canvas || !n) { return; }
		var cursor = canvas.querySelector(".aabc-chart__cursor");
		var dotD = canvas.querySelector(".aabc-chart__dot.is-d");
		var dotR = canvas.querySelector(".aabc-chart__dot.is-r");
		var tip = canvas.querySelector(".aabc-chart__tip");
		var lang = document.documentElement.lang || undefined;
		var fmt = function (v) { try { return new Intl.NumberFormat(lang, { useGrouping: "always" }).format(v); } catch (err) { return String(v); } };
		var xPct = function (i) { return (n > 1 ? 8 + i * (984 / (n - 1)) : 500) / 10; };
		var yPct = function (v) { return (8 + 224 * (1 - v / (data.top || 4))) / 2.4; };
		var hide = function () { [cursor, dotD, dotR, tip].forEach(function (el) { if (el) { el.hidden = true; } }); };
		var esc = function (t) { var d = document.createElement("span"); d.textContent = t; return d.innerHTML; };
		if (!chart.classList.contains("is-empty")) {
			canvas.addEventListener("mousemove", function (e) {
				var r = canvas.getBoundingClientRect();
				var ratio = Math.min(1, Math.max(0, ((e.clientX - r.left) / r.width * 1000 - 8) / 984));
				var i = Math.round(ratio * (n - 1));
				var d = days[i];
				if (!d || d.a === null) { hide(); return; }
				var left = xPct(i) + "%";
				cursor.style.left = left; cursor.hidden = false;
				dotD.style.left = left; dotD.style.top = yPct(d.a) + "%"; dotD.hidden = false;
				dotR.style.left = left; dotR.style.top = yPct(d.b) + "%"; dotR.hidden = false;
				var rows = "";
				if (!chart.classList.contains("hide-detected")) { rows += "<p><span><i style=\"background:hsl(0 88% 55%)\"></i>" + esc(data.labels[0]) + "</span><strong>" + fmt(d.a) + "</strong></p>"; }
				if (!chart.classList.contains("hide-recoveries")) { rows += "<p><span><i style=\"background:hsl(152 62% 42%)\"></i>" + esc(data.labels[1]) + "</span><strong>" + fmt(d.b) + "</strong></p>"; }
				tip.innerHTML = "<b>" + esc(d.d) + "</b>" + rows;
				tip.hidden = false;
				var right = xPct(i) > 60;
				tip.style.left = right ? "auto" : "calc(" + left + " + 14px)";
				tip.style.right = right ? "calc(" + (100 - xPct(i)) + "% + 14px)" : "auto";
			});
			canvas.addEventListener("mouseleave", hide);
		}
		var section = chart.closest ? chart.closest(".aabc-ags") : null;
		var toggles = section ? Array.prototype.slice.call(section.querySelectorAll("[data-aabc-series]")) : [];
		toggles.forEach(function (btn) {
			btn.addEventListener("click", function () {
				var on = btn.classList.contains("is-on");
				// At least one series stays visible.
				if (on && toggles.filter(function (b) { return b.classList.contains("is-on"); }).length < 2) { return; }
				btn.classList.toggle("is-on", !on);
				btn.setAttribute("aria-pressed", on ? "false" : "true");
				chart.classList.toggle("hide-" + btn.getAttribute("data-aabc-series"), on);
				hide();
			});
		});
	});

	// Tabs: Home (default), Configuration, Account and usage, Statistics. The choice survives the reloads that follow an action.
	var tabs = Array.prototype.slice.call(document.querySelectorAll("[data-aabc-tab]"));
	var TAB_KEY = "aabc-tab";
	function selectTab(key, focus) {
		if (!tabs.some(function (t) { return t.getAttribute("data-aabc-tab") === key; })) { return false; }
		var found = false;
		tabs.forEach(function (t) {
			var on = t.getAttribute("data-aabc-tab") === key;
			found = found || on;
			t.setAttribute("aria-selected", on ? "true" : "false");
			t.tabIndex = on ? 0 : -1;
			var panel = document.getElementById(t.getAttribute("aria-controls"));
			if (panel) { panel.hidden = !on; }
			if (on && focus) { t.focus(); }
		});
		if (found) {
			try { window.sessionStorage.setItem(TAB_KEY, key + "|" + Date.now()); } catch (err) { /* private mode */ }
		}
		return found;
	}
	if (tabs.length) {
		var initial = null;
		var m = /^#aabc-(home|settings|account|stats)$/.exec(window.location.hash || "");
		if (m) {
			initial = m[1];
		} else {
			// The tab chosen just before: the page reloads after an action and should come back to it. Not on a later visit,
			// and never over the tab the server opens on (first-party steps or domain check pending).
			try {
				var saved = (window.sessionStorage.getItem(TAB_KEY) || "").split("|");
				initial = saved[0] && Date.now() - (parseInt(saved[1], 10) || 0) < 120000 ? saved[0] : null;
			} catch (err) { initial = null; }
			var row = document.querySelector("[data-aabc-start]");
			if (row && row.getAttribute("data-aabc-start") !== "home") { initial = null; }
		}
		if (initial && !selectTab(initial, false)) { initial = null; }
		tabs.forEach(function (t, i) {
			t.addEventListener("click", function () {
				selectTab(t.getAttribute("data-aabc-tab"), false);
				// With the navbar stuck at the top and the page scrolled down, bring the new section into view.
				var nav = t.closest ? t.closest(".aabc-nav") : null;
				var panel = document.getElementById(t.getAttribute("aria-controls"));
				if (nav && panel && panel.getBoundingClientRect().top < nav.getBoundingClientRect().bottom) {
					window.scrollTo({ top: window.scrollY + panel.getBoundingClientRect().top - nav.getBoundingClientRect().height - 60, behavior: "smooth" });
				}
			});
			t.addEventListener("keydown", function (e) {
				var next = null;
				if (e.key === "ArrowRight") { next = tabs[(i + 1) % tabs.length]; }
				else if (e.key === "ArrowLeft") { next = tabs[(i - 1 + tabs.length) % tabs.length]; }
				else if (e.key === "Home") { next = tabs[0]; }
				else if (e.key === "End") { next = tabs[tabs.length - 1]; }
				if (next) {
					e.preventDefault();
					selectTab(next.getAttribute("data-aabc-tab"), true);
				}
			});
		});
	}

	// In-page links that jump to a setting and highlight it for a moment.
	Array.prototype.forEach.call(document.querySelectorAll("[data-aabc-goto]"), function (link) {
		link.addEventListener("click", function (e) {
			var target = document.getElementById(link.getAttribute("data-aabc-goto"));
			if (!target) { return; }
			e.preventDefault();
			var holder = target.closest ? target.closest("[role=tabpanel]") : null;
			if (holder && holder.hidden) {
				selectTab(holder.id.replace("aabc-panel-", ""), false);
			}
			target.scrollIntoView({ block: "center", behavior: "smooth" });
			// Replay the effect on every click: drop the class, force a reflow, add it again.
			window.clearTimeout(target._aabcSpot);
			target.classList.remove("is-highlight");
			void target.getBoundingClientRect();
			target.classList.add("is-highlight");
			var input = target.querySelector("input");
			if (input) { window.setTimeout(function () { input.focus({ preventScroll: true }); }, 450); }
			target._aabcSpot = window.setTimeout(function () { target.classList.remove("is-highlight"); }, 3600);
		});
	});

	// Copy buttons.
	Array.prototype.forEach.call(document.querySelectorAll("[data-aabc-copy]"), function (btn) {
		btn.addEventListener("click", function () {
			var text = btn.getAttribute("data-aabc-copy");
			var done = function () {
				var holder = btn.querySelector("span:not(.aabc-lqbtn__line)") || btn;
				var old = holder.textContent;
				holder.textContent = i18n.copied || "Copied";
				window.setTimeout(function () { holder.textContent = old; }, 1500);
			};
			if (navigator.clipboard && window.isSecureContext) {
				navigator.clipboard.writeText(text).then(done, function () { window.prompt("", text); });
			} else {
				window.prompt("", text);
			}
		});
	});

	// Settings form.
	var form = document.querySelector('[data-aabc-form="settings"]');
	if (form) {
		form.addEventListener("submit", function (e) {
			e.preventDefault();
			var fd = new FormData(form);
			var saved = form.querySelector(".aabc-saved");
			rest("settings", { skip_logged_in: fd.get("skip_logged_in") === "1", insertion: fd.get("insertion") || "auto", excluded: fd.get("excluded") || "" })
				.then(function (res) {
					if (res.data && res.data.ok) {
						if (saved) { saved.hidden = false; }
						// The header and the protection section reflect the settings: repaint.
						reloadSoon(900);
					} else {
						showFlash("error", (res.data && res.data.message) || i18n.networkError || "Error");
					}
				}, function () { showFlash("error", i18n.networkError || "Error"); });
		});
	}

	// Waiting for approval: poll the plugin's own endpoint (the device code never leaves PHP).
	if (cfg.pending && document.querySelector("[data-aabc-waiting]")) {
		var interval = Math.max(3, parseInt(cfg.pending.interval, 10) || 5) * 1000;
		var expires = parseInt(cfg.pending.expires_at, 10) || 0;
		var blockedNow = cfg.pending.blocked && cfg.pending.blocked.reason ? cfg.pending.blocked.reason : null;
		var tick = function () {
			if (expires && Date.now() / 1000 > expires) {
				reloadPage();
				return;
			}
			rest("connect/poll", {}).then(function (res) {
				var st = res.data && res.data.status;
				if (st === "error") {
					// Service or network hiccup: keep waiting, a little slower, instead of reloading in a loop.
					window.setTimeout(tick, interval * 2);
					return;
				}
				if (st && st !== "pending") {
					reloadPage();
					return;
				}
				// The approval got stuck (site limit, domain in another account) or unstuck: repaint the card.
				if (st === "pending" && (res.data.blocked || null) !== blockedNow) {
					reloadPage();
					return;
				}
				window.setTimeout(tick, interval);
			}, function () { window.setTimeout(tick, interval * 2); });
		};
		window.setTimeout(tick, interval);
	}
})();
