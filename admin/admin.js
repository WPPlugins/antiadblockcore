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
		flash.className = "notice notice-" + kind;
		flash.querySelector("p").textContent = text;
		flash.hidden = false;
		flash.scrollIntoView({ block: "nearest" });
	}

	function rest(path, body) {
		return fetch(cfg.restUrl + path, {
			method: "POST",
			credentials: "same-origin",
			headers: { "Content-Type": "application/json", "X-WP-Nonce": cfg.nonce },
			body: JSON.stringify(body || {})
		}).then(function (r) {
			return r.json().then(function (d) { return { status: r.status, data: d || {} }; },
				function () { return { status: r.status, data: {} }; });
		});
	}

	function reloadSoon(ms) {
		window.setTimeout(function () { window.location.reload(); }, ms);
	}

	// Action buttons: start, cancel, verify, check, pagecheck, delivery, disconnect.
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
			var body = {};
			try {
				body = JSON.parse(btn.getAttribute("data-aabc-body") || "{}");
			} catch (err) {
				body = {};
			}
			var labelHtml = btn.innerHTML;
			btn.disabled = true;
			btn.classList.add("is-busy");
			btn.textContent = btn.getAttribute("data-aabc-busy") || i18n.working || "Working…";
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
			rest(action, body).then(function (res) {
				var d = res.data;
				if (action === "start") {
					if (d && d.ok && d.pending && d.pending.verify_url) {
						if (tab) { tab.location.href = d.pending.verify_url; }
						window.location.reload();
						return;
					}
					if (tab) { tab.close(); }
				}
				if (d && d.stay && d.message) {
					showFlash(d.ok ? "success" : "warning", d.message);
					restore();
					if (d.ok !== undefined) { reloadSoon(2200); }
					return;
				}
				if (action === "verify" && d && d.ok === false && d.message) {
					showFlash("warning", d.message);
					restore();
					reloadSoon(2500);
					return;
				}
				if (d && d.ok === false && d.message) {
					showFlash("error", d.message);
					restore();
					return;
				}
				window.location.reload();
			}, function () {
				if (tab) { tab.close(); }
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
					window.location.reload();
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

	// "Get code": show or hide the code panel.
	Array.prototype.forEach.call(document.querySelectorAll("[data-aabc-toggle]"), function (btn) {
		var panel = document.getElementById(btn.getAttribute("data-aabc-toggle"));
		if (!panel) {
			return;
		}
		var label = btn.textContent;
		btn.addEventListener("click", function () {
			panel.hidden = !panel.hidden;
			btn.setAttribute("aria-expanded", panel.hidden ? "false" : "true");
			btn.textContent = panel.hidden ? label : (i18n.hideCode || label);
			if (!panel.hidden) {
				panel.scrollIntoView({ block: "nearest", behavior: "smooth" });
			}
		});
	});

	// In-page links that jump to a setting and highlight it for a moment.
	Array.prototype.forEach.call(document.querySelectorAll("[data-aabc-goto]"), function (link) {
		link.addEventListener("click", function (e) {
			var target = document.getElementById(link.getAttribute("data-aabc-goto"));
			if (!target) { return; }
			e.preventDefault();
			target.scrollIntoView({ block: "center", behavior: "smooth" });
			target.classList.add("is-highlight");
			var input = target.querySelector("input");
			if (input) { window.setTimeout(function () { input.focus({ preventScroll: true }); }, 400); }
			window.setTimeout(function () { target.classList.remove("is-highlight"); }, 2200);
		});
	});

	// Copy buttons.
	Array.prototype.forEach.call(document.querySelectorAll("[data-aabc-copy]"), function (btn) {
		btn.addEventListener("click", function () {
			var text = btn.getAttribute("data-aabc-copy");
			var done = function () {
				var old = btn.textContent;
				btn.textContent = i18n.copied || "Copied";
				window.setTimeout(function () { btn.textContent = old; }, 1500);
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
						showFlash("error", i18n.networkError || "Error");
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
				window.location.reload();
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
					window.location.reload();
					return;
				}
				// The approval got stuck (site limit, domain in another account) or unstuck: repaint the card.
				if (st === "pending" && (res.data.blocked || null) !== blockedNow) {
					window.location.reload();
					return;
				}
				window.setTimeout(tick, interval);
			}, function () { window.setTimeout(tick, interval * 2); });
		};
		window.setTimeout(tick, interval);
	}
})();
