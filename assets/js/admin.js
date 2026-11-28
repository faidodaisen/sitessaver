(function ($) {
    'use strict';

    var SS = SitesSaver;

    // ---------- NOTIFICATIONS (toasts + dialogs) ----------
    //
    // Used instead of native alert() / confirm() / prompt(), which are a
    // poor fit here:
    //   - they block the JS thread, so in-flight progress modals freeze
    //   - they can't be styled, so they break the plugin's visual language
    //   - Chrome suppresses them outright in cross-origin iframes, which
    //     silently swallowed confirmations for users embedding wp-admin
    //   - the text can't be translated through WordPress's i18n pipeline
    //
    // The replacements are async (callback-based) rather than blocking, so
    // every former `if (!confirm(...)) return;` guard had to become a
    // continuation. See the call sites below.

    var sitessaverNotify = (function () {

        function esc(str) {
            return $('<div/>').text(str == null ? '' : String(str)).html();
        }

        // Body scroll-lock is shared between the progress modal, the
        // restore-complete modal, and dialogs. Deriving it from what is
        // actually on screen avoids refcount drift, where one layer closes
        // and unlocks scrolling for a layer that is still open.
        function syncScrollLock() {
            var open = $('.sitessaver-modal-backdrop:visible, .sitessaver-dialog-backdrop').length > 0;
            $('body').toggleClass('sitessaver-modal-open', open);
        }

        // ---- Toasts ----

        var ICONS = {
            success: 'ri-checkbox-circle-fill',
            error:   'ri-error-warning-fill',
            warning: 'ri-alert-fill',
            info:    'ri-information-fill'
        };

        var DEFAULT_TITLES = {
            success: 'Success',
            error:   'Error',
            warning: 'Warning',
            info:    'Notice'
        };

        function stack() {
            var $s = $('#sitessaver-toast-stack');
            if (!$s.length) {
                $s = $('<div id="sitessaver-toast-stack" class="sitessaver-toast-stack" role="region" aria-label="Notifications" aria-live="polite"></div>');
                $('body').append($s);
            }
            return $s;
        }

        function dismiss($toast) {
            if (!$toast.length || $toast.hasClass('is-leaving')) return;
            $toast.addClass('is-leaving');
            setTimeout(function () { $toast.remove(); }, 240);
        }

        /**
         * @param {Object} opts
         *   type      success|error|warning|info   (default info)
         *   title     heading; falls back to a per-type default
         *   message   body text
         *   html      set true when `message` is trusted markup (download links)
         *   duration  ms before auto-dismiss; 0 keeps it until dismissed
         */
        function toast(opts) {
            opts = opts || {};
            var type = ICONS[opts.type] ? opts.type : 'info';
            var title = opts.title !== undefined ? opts.title : DEFAULT_TITLES[type];
            // Errors stay longer; they usually carry text worth reading.
            var duration = opts.duration !== undefined
                ? opts.duration
                : (type === 'error' ? 9000 : 5000);

            var body = opts.html ? (opts.message || '') : esc(opts.message || '');

            var $toast = $(
                '<div class="sitessaver-toast sitessaver-toast-' + type + '" role="' + (type === 'error' ? 'alert' : 'status') + '">' +
                    '<span class="sitessaver-toast-icon"><i class="' + ICONS[type] + '"></i></span>' +
                    '<div class="sitessaver-toast-body">' +
                        (title ? '<strong class="sitessaver-toast-title">' + esc(title) + '</strong>' : '') +
                        '<span class="sitessaver-toast-message">' + body + '</span>' +
                    '</div>' +
                    '<button type="button" class="sitessaver-toast-close" aria-label="Dismiss notification">' +
                        '<i class="ri-close-line"></i>' +
                    '</button>' +
                '</div>'
            );

            if (duration > 0) {
                $toast.append(
                    $('<span class="sitessaver-toast-timer" aria-hidden="true"></span>')
                        .css('animation-duration', duration + 'ms')
                );
            }

            $toast.on('click', '.sitessaver-toast-close', function () { dismiss($toast); });

            stack().append($toast);

            if (duration > 0) {
                // Hovering pauses the countdown so a long message stays
                // readable; the CSS bar is paused in lockstep.
                var remaining = duration;
                var startedAt = Date.now();
                var timer = setTimeout(function () { dismiss($toast); }, remaining);

                $toast.on('mouseenter', function () {
                    clearTimeout(timer);
                    remaining -= (Date.now() - startedAt);
                    $toast.addClass('is-paused');
                });

                $toast.on('mouseleave', function () {
                    if (remaining <= 0) { dismiss($toast); return; }
                    startedAt = Date.now();
                    $toast.removeClass('is-paused');
                    timer = setTimeout(function () { dismiss($toast); }, remaining);
                });
            }

            return $toast;
        }

        // ---- Dialogs (confirm / prompt / alert) ----

        var DIALOG_ICONS = {
            danger:  'ri-error-warning-line',
            warning: 'ri-alert-line',
            success: 'ri-checkbox-circle-line',
            primary: 'ri-question-line'
        };

        /**
         * Modal dialog. Async: pass onConfirm / onCancel.
         *
         * @param {Object} o
         *   title, message, html
         *   tone         danger|warning|success|primary (styles icon + button)
         *   confirmText, cancelText  (cancelText null hides the cancel button)
         *   input        {label, value, placeholder, required} to render a prompt
         *   onConfirm(value), onCancel()
         */
        function dialog(o) {
            o = o || {};
            var tone = DIALOG_ICONS[o.tone] ? o.tone : 'primary';
            var hasInput = !!o.input;
            var showCancel = o.cancelText !== null;
            var settled = false;

            var $prev = $(document.activeElement);

            var msg = o.html ? (o.message || '') : esc(o.message || '');

            var html =
                '<div class="sitessaver-dialog-backdrop">' +
                    '<div class="sitessaver-dialog sitessaver-dialog-' + tone + '" role="dialog" aria-modal="true" aria-labelledby="sitessaver-dialog-title">' +
                        '<div class="sitessaver-dialog-head">' +
                            '<div class="sitessaver-dialog-icon"><i class="' + DIALOG_ICONS[tone] + '"></i></div>' +
                            '<h2 class="sitessaver-dialog-title" id="sitessaver-dialog-title">' + esc(o.title || 'Please confirm') + '</h2>' +
                        '</div>' +
                        (msg ? '<p class="sitessaver-dialog-message">' + msg + '</p>' : '') +
                        (hasInput
                            ? '<div class="sitessaver-dialog-field">' +
                                  (o.input.label ? '<label for="sitessaver-dialog-input">' + esc(o.input.label) + '</label>' : '') +
                                  '<input type="text" id="sitessaver-dialog-input" value="' + esc(o.input.value || '') + '"' +
                                      ' placeholder="' + esc(o.input.placeholder || '') + '" />' +
                              '</div>'
                            : '') +
                        '<div class="sitessaver-dialog-actions">' +
                            (showCancel
                                ? '<button type="button" class="btn btn-outline sitessaver-dialog-cancel">' + esc(o.cancelText || 'Cancel') + '</button>'
                                : '') +
                            '<button type="button" class="btn ' +
                                (tone === 'danger' ? 'btn-danger' : 'btn-primary') +
                                ' sitessaver-dialog-confirm">' + esc(o.confirmText || 'Confirm') + '</button>' +
                        '</div>' +
                    '</div>' +
                '</div>';

            var $el = $(html);
            $('body').append($el);
            syncScrollLock();

            function close() {
                $el.remove();
                $(document).off('keydown.sitessaverDialog');
                syncScrollLock();
                // Return focus to whatever opened the dialog, so keyboard
                // users are not dumped back at the top of the document.
                if ($prev && $prev.length && document.contains($prev[0])) {
                    try { $prev.trigger('focus'); } catch (e) {}
                }
            }

            function cancel() {
                if (settled) return;
                settled = true;
                close();
                if (o.onCancel) o.onCancel();
            }

            // Named `accept`, not `confirm`: a local function called confirm()
            // shadows window.confirm inside this closure, which is exactly the
            // thing this module exists to stop anyone calling by accident.
            function accept() {
                if (settled) return;
                var value = hasInput ? $el.find('#sitessaver-dialog-input').val() : true;
                if (hasInput && o.input.required && !$.trim(String(value))) {
                    $el.find('#sitessaver-dialog-input').trigger('focus');
                    return;
                }
                settled = true;
                close();
                if (o.onConfirm) o.onConfirm(value);
            }

            $el.on('click', '.sitessaver-dialog-confirm', accept);
            $el.on('click', '.sitessaver-dialog-cancel', cancel);

            // Click on the backdrop (never the panel) dismisses.
            $el.on('click', function (e) {
                if (e.target === $el[0]) cancel();
            });

            $(document).on('keydown.sitessaverDialog', function (e) {
                if (e.key === 'Escape') {
                    cancel();
                } else if (e.key === 'Enter' && hasInput && $(e.target).is('#sitessaver-dialog-input')) {
                    e.preventDefault();
                    accept();
                } else if (e.key === 'Tab') {
                    // Keep focus inside the dialog while it is open.
                    var $f = $el.find('button, input').filter(':visible');
                    if (!$f.length) return;
                    var first = $f[0];
                    var last  = $f[$f.length - 1];
                    if (e.shiftKey && document.activeElement === first) {
                        e.preventDefault();
                        last.focus();
                    } else if (!e.shiftKey && document.activeElement === last) {
                        e.preventDefault();
                        first.focus();
                    }
                }
            });

            // Focus the input for prompts, otherwise the safe (cancel) button
            // for destructive dialogs so Enter never destroys anything.
            setTimeout(function () {
                if (hasInput) {
                    $el.find('#sitessaver-dialog-input').trigger('focus').trigger('select');
                } else if (tone === 'danger' && showCancel) {
                    $el.find('.sitessaver-dialog-cancel').trigger('focus');
                } else {
                    $el.find('.sitessaver-dialog-confirm').trigger('focus');
                }
            }, 50);

            return { close: cancel };
        }

        return {
            toast:   toast,
            success: function (message, opts) { return toast($.extend({ type: 'success', message: message }, opts || {})); },
            error:   function (message, opts) { return toast($.extend({ type: 'error',   message: message }, opts || {})); },
            warning: function (message, opts) { return toast($.extend({ type: 'warning', message: message }, opts || {})); },
            info:    function (message, opts) { return toast($.extend({ type: 'info',    message: message }, opts || {})); },
            confirm: dialog,
            prompt:  function (o) {
                return dialog($.extend({}, o, { input: o.input || { label: o.label, value: o.value, placeholder: o.placeholder } }));
            },
            alert: function (o) {
                return dialog($.extend({ cancelText: null, confirmText: 'OK' }, o));
            },
            syncScrollLock: syncScrollLock
        };
    })();

    // Exposed so other SitesSaver scripts (and debugging) can reuse it.
    window.sitessaverNotify = sitessaverNotify;

    // Several actions (save schedule, delete backup, rename label) must reload
    // the page so the server-rendered table and cron status stay truthful. A
    // toast fired right before location.reload() would be destroyed with the
    // document, so park it in sessionStorage and replay it on the way back.
    var SS_FLASH_KEY = 'sitessaver_flash';

    function sitessaverFlash(type, message, title) {
        try {
            sessionStorage.setItem(SS_FLASH_KEY, JSON.stringify({
                type: type, message: message, title: title
            }));
        } catch (e) {
            // Private-mode Safari and some hardened setups throw on write.
            // A missing confirmation toast is not worth breaking the action.
        }
    }

    function sitessaverReplayFlash() {
        var raw;
        try {
            raw = sessionStorage.getItem(SS_FLASH_KEY);
            if (raw) sessionStorage.removeItem(SS_FLASH_KEY);
        } catch (e) {
            return;
        }
        if (!raw) return;

        try {
            var f = JSON.parse(raw);
            sitessaverNotify.toast({ type: f.type, message: f.message, title: f.title });
        } catch (e) { /* malformed entry, ignore */ }
    }

    $(sitessaverReplayFlash);

    // ---------- HELPERS ----------


    function ajax(action, data, onSuccess, onError) {
        data.action = action;
        data.nonce = SS.nonce;

        $.ajax({
            url: SS.ajaxUrl,
            type: 'POST',
            data: data,
            dataType: 'json',
            success: function (res) {
                if (res.success) {
                    if (onSuccess) onSuccess(res.data);
                } else {
                    if (onError) onError(res.data || { message: SS.strings.error });
                }
            },
            error: function (xhr, status, error) {
                if (!onError) return;
                onError(errorFromXhr(xhr, status));
            },
            timeout: 300000 // 5 minutes
        });
    }

    // ---------- PLAIN-LANGUAGE ERRORS ----------
    //
    // Every failure the user sees answers: what happened, did anything on my
    // site change, what do I do now. The wording lives in PHP (Errors class)
    // and arrives as SS.errors, so a failure the SERVER reports and one only
    // the BROWSER can see (dropped connection, gateway timeout page) read the
    // same. The raw technical text is kept in a collapsed "Technical details"
    // line and in the plugin's log under a reference code.

    function errorFor(code, detail, ref) {
        var cat = (SS.errors && (SS.errors[code] || SS.errors.generic)) || {};
        return {
            code:    SS.errors && SS.errors[code] ? code : 'generic',
            title:   cat.title || 'Something went wrong',
            message: cat.message || SS.strings.error,
            hint:    cat.hint || '',
            detail:  detail || '',
            ref:     ref || null,
            log:     cat.log !== false
        };
    }

    // Turn a server error payload (code/title/message/hint/ref, or a bare
    // {message}) into the full error object.
    function normalizeError(data, fallbackCode) {
        if (data && data.title && data.message) {
            return $.extend(errorFor(data.code || fallbackCode || 'generic'), data);
        }
        var detail = (data && data.message) ? String(data.message) : '';
        return errorFor(fallbackCode || 'generic', detail);
    }

    function errorFromXhr(xhr, status, context) {
        var http = xhr && xhr.status ? xhr.status : 0;
        var body = xhr && xhr.responseJSON;

        // The server answered with our own JSON error, so use it as is.
        if (body && body.data && (body.data.title || body.data.message)) {
            return normalizeError(body.data);
        }

        var detail = (context ? context + ': ' : '') +
            (status === 'timeout' ? 'request timed out'
                : http ? 'HTTP ' + http + ' ' + ((xhr.statusText || '') + '').trim()
                : 'no response (' + (status || 'network') + ')');

        // A short snippet of an HTML error page often names the culprit
        // (LiteSpeed, nginx, Cloudflare, ModSecurity).
        if (xhr && typeof xhr.responseText === 'string' && xhr.responseText && !body) {
            var text = xhr.responseText.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
            if (text) detail += ': ' + text.slice(0, 180);
        }

        // WordPress answers a dead login/nonce with a bare "-1" or "0". A 403
        // or 406 with a real page behind it is a firewall (ModSecurity,
        // Imunify360, Cloudflare) refusing the request before WordPress ran.
        var raw = (xhr && typeof xhr.responseText === 'string') ? xhr.responseText.trim() : '';
        var looksFirewall = /mod_?security|imunify|not acceptable|request rejected|access denied|cloudflare|sucuri|wordfence|firewall/i.test(raw);
        var wpRefusal = raw === '' || raw === '-1' || raw === '0';

        var code;
        if (http === 413) code = 'request_too_large';
        else if (http === 406 || ((http === 403 || http === 429 || http === 501) && !wpRefusal && (looksFirewall || /<html/i.test(raw)))) code = 'request_blocked';
        else if (http === 403) code = 'session_expired';
        else if (status === 'timeout' || http === 504 || http === 524 || http === 408) code = 'server_timeout';
        else if (http >= 500) code = 'server_error';
        else if (http === 0) code = 'connection_lost';
        else code = 'generic';

        return errorFor(code, detail);
    }

    // Only http(s) links from the server/remote provider become hrefs.
    function safeUrl(u) {
        return typeof u === 'string' && /^https?:\/\//i.test(u) ? u : '';
    }

    function escapeHtml(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    // Render a failure into the result card under the form. Failures with no
    // server-side log entry yet (the browser saw them, the server didn't)
    // are reported so they get a reference code too.
    function showError($wrap, err, where) {
        err = err && err.title ? err : normalizeError(err);

        var $r = $wrap.find('.sitessaver-result').first();
        ensureResultCard($r);
        var $card = $r.find('.sitessaver-result-card');
        $r.show();
        if ($r.length && $r[0].scrollIntoView) $r[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
        $card.removeClass('success').addClass('error');
        $card.find('> i').attr('class', 'ri-error-warning-fill');
        $card.find('.sitessaver-result-title').text(err.title);

        var html = '<span class="sitessaver-error-message">' + escapeHtml(err.message) + '</span>';
        if (err.hint) {
            html += '<span class="sitessaver-error-hint">' + escapeHtml(err.hint) + '</span>';
        }
        html += '<span class="sitessaver-error-meta"></span>';
        if (err.detail) {
            html += '<details class="sitessaver-error-detail"><summary>Technical details</summary><code>' + escapeHtml(err.detail) + '</code></details>';
        }
        $r.find('.sitessaver-result-text').html(html);

        function renderRef(ref) {
            if (!ref) return;
            $r.find('.sitessaver-error-meta').html(
                'Reference <strong>SS-' + escapeHtml(ref) + '</strong>' +
                (SS.logUrl ? ' | <a href="' + escapeHtml(SS.logUrl) + '">View log</a>' : '')
            );
        }

        if (err.ref) {
            renderRef(err.ref);
        } else if (err.log !== false) {
            $.post(SS.ajaxUrl, {
                action: 'sitessaver_client_error',
                nonce:  SS.nonce,
                code:   err.code,
                detail: err.detail || err.message,
                where:  where || ''
            }).done(function (res) {
                if (res && res.success && res.data && res.data.ref) renderRef(res.data.ref);
            });
        }
    }

    // ---------- RESTORE-COMPLETE MODAL ----------
    // Mirrors the All-in-One WP Migration UX: after a successful restore we
    // force a logout + permalinks-save round-trip so the new plugin set
    // boots cleanly and rewrite rules are flushed.

    // Finalize redirect URL built server-side by Import::build_finalize_redirect_url().
    // Points at wp-login.php with redirect_to=<permalinks?sitessaver_finalize=TOKEN>.
    // Why we navigate there instead of calling an AJAX finalize:
    //   The browser's auth cookie was issued by the PRE-restore DB. ANY
    //   server-side action that relies on current-user context (AJAX nonce,
    //   capability checks, wp_logout action hooks from third-party plugins,
    //   even some Cloudflare/WAF rules) can fail because user context is
    //   effectively undefined. Navigating straight to wp-login.php sidesteps
    //   all of it. The user re-authenticates with the backup's credentials,
    //   and the deferred finalization runs under the fresh session when the
    //   browser lands on options-permalink.php?sitessaver_finalize=TOKEN.
    var sitessaverFinalizeUrl = '';

    function showRestoreCompleteModal(payload) {
        // payload: { finalize_url }.
        if (typeof payload === 'object' && payload) {
            if (typeof payload.finalize_url === 'string' && payload.finalize_url) {
                sitessaverFinalizeUrl = payload.finalize_url;
            }
        }
        // Don't stack modals.
        if ($('#sitessaver-restore-modal').length) return;

        var html = ''
            + '<div id="sitessaver-restore-modal" class="sitessaver-modal-backdrop">'
            +   '<div class="sitessaver-modal" role="dialog" aria-modal="true" aria-labelledby="sitessaver-modal-title">'
            +     '<div class="sitessaver-modal-icon"><i class="ri-checkbox-circle-fill"></i></div>'
            +     '<h2 id="sitessaver-modal-title">Restore complete</h2>'
            +     '<p class="sitessaver-modal-lead">Your site has been restored. To finish, we need to reload WordPress with the restored plugins and theme:</p>'
            +     '<ol class="sitessaver-modal-steps">'
            +       '<li><strong>You will be logged out</strong> automatically.</li>'
            +       '<li><strong>Log in again</strong> using the restored site\u2019s credentials.</li>'
            +       '<li>You\u2019ll land on <em>Settings \u2192 Permalinks</em>. Click <strong>Save Changes</strong> <u>twice</u> to flush rewrite rules.</li>'
            +     '</ol>'
            +     '<div class="sitessaver-modal-actions">'
            +       '<button type="button" class="btn btn-primary" id="sitessaver-finalize-btn">'
            +         '<i class="ri-logout-box-r-line"></i> Finish & log out'
            +       '</button>'
            +     '</div>'
            +     '<p class="sitessaver-modal-footnote">Do not close this tab until you\u2019ve completed the two permalinks saves.</p>'
            +   '</div>'
            + '</div>';

        $('body').append(html);
        sitessaverNotify.syncScrollLock();

        $('#sitessaver-finalize-btn').on('click', function () {
            var $btn = $(this).prop('disabled', true);
            $btn.html('<i class="ri-loader-4-line ri-spin"></i> Logging out...');

            // We don't clear the auth cookies from JavaScript. WordPress sets
            // them HttpOnly (see pluggable.php,
            // `setcookie( LOGGED_IN_COOKIE, ..., true )`), so document.cookie
            // cannot touch the only cookies that matter. The logout is
            // forced server-side instead: the finalize URL carries `reauth=1`,
            // which makes wp-login.php call wp_clear_auth_cookie() and show
            // the login prompt even when the existing session is still valid
            // (which it is whenever the backup came from this same site, since
            // the auth salts are unchanged).

            // Direct navigation, no AJAX. If for any reason the server-built
            // URL isn't available, fall back to wp-login.php.
            var target = sitessaverFinalizeUrl;
            if (!target) {
                // Root-relative on purpose: an absolute URL built from the
                // restored siteurl can point at a different host than the one
                // the browser is on, and WordPress's wp_validate_redirect()
                // then discards it and sends the user to the dashboard.
                target = '/wp-login.php?reauth=1';
            }
            window.location.href = target;
        });
    }

    function updateProgress($wrap, pct, text) {
        var $p = $wrap.find('.sitessaver-progress');
        $p.show();
        $p.find('.sitessaver-progress-fill').removeClass('indeterminate').css('width', pct + '%');
        $p.find('.step-label').text(text);
        $p.find('.step-pct').text(pct + '%');
    }

    function hideProgress($wrap) {
        var $p = $wrap.find('.sitessaver-progress');
        $p.find('.sitessaver-progress-fill').removeClass('indeterminate').css('width', '0%');
        $p.hide();
    }

    // Some screens (Backups) ship an empty result container; build the card
    // on first use so a message is never written into nothing.
    function ensureResultCard($r) {
        if (!$r.find('.sitessaver-result-card').length) {
            $r.html(
                '<div class="sitessaver-result-card"><i></i><div>' +
                '<strong style="display:block;" class="sitessaver-result-title"></strong>' +
                '<span class="sitessaver-result-text"></span></div></div>'
            );
        }
    }

    function showResult($wrap, msg, isError) {
        var $r = $wrap.find('.sitessaver-result').first();
        ensureResultCard($r);
        $r.show();
        var $card = $r.find('.sitessaver-result-card');
        $card.removeClass('success error').addClass(isError ? 'error' : 'success');
        $card.find('i').attr('class', isError ? 'ri-error-warning-fill' : 'ri-checkbox-circle-fill');
        // The heading is markup, not part of the message: leaving it on
        // "Success!" while showing a failure produced the nonsensical
        // "Success! / An error occurred." card.
        $card.find('.sitessaver-result-title').text(isError ? 'Failed' : 'Success!');
        $r.find('.sitessaver-result-text').html(msg);
    }

    // ---------- PROGRESS MODAL ----------

    var sitessaverModal = {
        $el: null,
        cancelable: true,
        onCancel: null,

        build: function () {
            if ($('#sitessaver-progress-modal').length) return;
            var html =
                '<div id="sitessaver-progress-modal" class="sitessaver-modal-backdrop" style="display:none;">' +
                  '<div class="sitessaver-modal" role="dialog" aria-modal="true">' +
                    '<div class="sitessaver-progress-modal-icon" id="sitessaver-pm-icon"><i class="ri-loader-4-line ri-spin"></i></div>' +
                    '<h2 id="sitessaver-pm-title"></h2>' +
                    '<p class="sitessaver-progress-modal-subtitle" id="sitessaver-pm-subtitle"></p>' +
                    '<ol class="sitessaver-step-list" id="sitessaver-pm-step-list"></ol>' +
                    '<div class="sitessaver-progress-modal-bar-wrap">' +
                      '<div class="sitessaver-progress" style="display:block;">' +
                        '<div class="sitessaver-progress-text">' +
                          '<span class="step-label"></span>' +
                          '<span class="step-pct">0%</span>' +
                        '</div>' +
                        '<div class="sitessaver-progress-bar"><div class="sitessaver-progress-fill"></div></div>' +
                      '</div>' +
                    '</div>' +
                    '<div class="sitessaver-progress-modal-caution">' +
                      '<i class="ri-alert-line"></i>' +
                      '<span id="sitessaver-pm-caution"></span>' +
                    '</div>' +
                    '<div class="sitessaver-cancel-confirm" id="sitessaver-cancel-confirm">' +
                      '<p><i class="ri-error-warning-line"></i> Are you sure you want to cancel?</p>' +
                      '<div class="sitessaver-cancel-confirm-actions">' +
                        '<button type="button" class="btn btn-outline" id="sitessaver-cancel-no">No, continue</button>' +
                        '<button type="button" class="btn" style="background:var(--sitessaver-danger);color:#fff;border-color:var(--sitessaver-danger);" id="sitessaver-cancel-yes">Yes, cancel</button>' +
                      '</div>' +
                    '</div>' +
                    '<div class="sitessaver-progress-modal-actions">' +
                      '<button type="button" class="btn btn-outline" id="sitessaver-pm-cancel-btn"><i class="ri-close-line"></i> Cancel</button>' +
                    '</div>' +
                  '</div>' +
                '</div>';
            $('body').append(html);
            this.$el = $('#sitessaver-progress-modal');

            var self = this;
            $(document).on('click', '#sitessaver-pm-cancel-btn', function () {
                if (!self.cancelable) return;
                $('#sitessaver-cancel-confirm').slideDown(150);
                $(this).prop('disabled', true);
            });
            $(document).on('click', '#sitessaver-cancel-no', function () {
                $('#sitessaver-cancel-confirm').slideUp(150);
                $('#sitessaver-pm-cancel-btn').prop('disabled', false);
            });
            $(document).on('click', '#sitessaver-cancel-yes', function () {
                if (self.onCancel) self.onCancel();
            });
        },

        open: function (opts) {
            this.build();
            this.cancelable = opts.cancelable !== false;
            this.onCancel   = opts.onCancel || null;

            $('#sitessaver-pm-icon').attr('class', 'sitessaver-progress-modal-icon' + (opts.warning ? ' is-warning' : ''));
            $('#sitessaver-pm-icon i').attr('class', 'ri-loader-4-line ri-spin');
            $('#sitessaver-pm-title').text(opts.title || '');
            $('#sitessaver-pm-subtitle').text(opts.subtitle || '');
            $('#sitessaver-pm-caution').text(opts.caution || 'Do not close this tab or navigate away while the operation is running.');
            // 'info' = the work carries on without this tab; 'warning' (the
            // default) = closing the tab would stop or lose it.
            var info = opts.cautionTone === 'info';
            $('.sitessaver-progress-modal-caution').toggleClass('is-info', info)
                .children('i').attr('class', info ? 'ri-information-line' : 'ri-alert-line');
            $('#sitessaver-cancel-confirm').hide();
            $('#sitessaver-pm-cancel-btn').prop('disabled', false).toggle(!!this.cancelable);
            this.setProgress(0, '');
            this.clearSteps();
            this.$el.fadeIn(200);
            $('body').addClass('sitessaver-modal-open');
        },

        // Build the step checklist for flows with named, ordered phases
        // (export's 9-step pipeline, import's restore phases). Flows that
        // don't pass steps keep the plain bar + single label they always
        // had. The list only appears where there is something real to list.
        //
        // @param steps list<{id: string, label: string}>
        setSteps: function (steps) {
            var $list = $('#sitessaver-pm-step-list');
            if (!steps || !steps.length) {
                $list.hide().empty();
                return;
            }
            var html = '';
            for (var i = 0; i < steps.length; i++) {
                html +=
                    '<li class="sitessaver-step is-pending" data-step-id="' + escapeHtml(steps[i].id) + '">' +
                      '<span class="sitessaver-step-icon"><i class="ri-checkbox-circle-line"></i></span>' +
                      '<span class="sitessaver-step-label">' + escapeHtml(steps[i].label) + '</span>' +
                    '</li>';
            }
            $list.html(html).show();
        },

        clearSteps: function () {
            $('#sitessaver-pm-step-list').hide().empty();
        },

        // Mark every step before `key` done, `key` itself active, the rest
        // still pending. `key` is either a step id (import's phases, which
        // can repeat (e.g. 'extract' fires once per chain member), so
        // matching by id rather than a fixed index still lands on the right
        // row) or a numeric index (export's flat step list).
        setActiveStep: function (key) {
            var $items = $('#sitessaver-pm-step-list').children();
            if (!$items.length) return;

            var activeIndex = typeof key === 'number'
                ? key
                : $items.toArray().findIndex(function (el) { return el.getAttribute('data-step-id') === key; });

            if (activeIndex < 0) return;

            $items.each(function (i) {
                var $li = $(this);
                $li.removeClass('is-pending is-active is-done');
                if (i < activeIndex) {
                    $li.addClass('is-done');
                    $li.find('.sitessaver-step-icon i').attr('class', 'ri-checkbox-circle-fill');
                } else if (i === activeIndex) {
                    $li.addClass('is-active');
                    $li.find('.sitessaver-step-icon i').attr('class', 'ri-loader-4-line ri-spin');
                } else {
                    $li.addClass('is-pending');
                    $li.find('.sitessaver-step-icon i').attr('class', 'ri-checkbox-circle-line');
                }
            });
        },

        // All steps done (the final "completed" frame just before done()
        // swaps the header icon). Called once a flow's last status report
        // confirms completion, never assumed from the client's own count.
        completeSteps: function () {
            $('#sitessaver-pm-step-list').children().each(function () {
                var $li = $(this);
                $li.removeClass('is-pending is-active').addClass('is-done');
                $li.find('.sitessaver-step-icon i').attr('class', 'ri-checkbox-circle-fill');
            });
        },


        setProgress: function (pct, label) {
            var $p = this.$el.find('.sitessaver-progress');
            $p.find('.sitessaver-progress-fill').removeClass('indeterminate').css('width', pct + '%');
            $p.find('.step-label').text(label);
            $p.find('.step-pct').text(pct + '%');
        },

        setIndeterminate: function (label) {
            var $p = this.$el.find('.sitessaver-progress');
            $p.find('.sitessaver-progress-fill').addClass('indeterminate').css('width', '100%');
            $p.find('.step-label').text(label);
            $p.find('.step-pct').text('');
        },

        disableCancel: function (reason) {
            this.cancelable = false;
            var $btn = $('#sitessaver-pm-cancel-btn');
            $btn.prop('disabled', true);
            if (reason) $btn.text(reason);
            $('#sitessaver-cancel-confirm').hide();
        },

        done: function (iconClass) {
            $('#sitessaver-pm-icon i').attr('class', iconClass || 'ri-checkbox-circle-fill').css('color', 'var(--sitessaver-success)');
            $('#sitessaver-pm-icon').removeClass('is-warning');
            $('#sitessaver-pm-cancel-btn').hide();
            $('#sitessaver-cancel-confirm').hide();
        },

        close: function () {
            if (this.$el) {
                // Recompute the lock after the fade finishes rather than
                // dropping it unconditionally: the restore flow opens the
                // restore-complete modal while this one is closing, and an
                // unconditional removeClass left that modal scrollable.
                this.$el.fadeOut(200, function () {
                    sitessaverNotify.syncScrollLock();
                });
            }
        }
    };


    // ---------- EXPORT ----------

    $(document).on('submit', '#sitessaver-export-form', function (e) {
        e.preventDefault();
        var $form = $(this);
        var $btn  = $('#sitessaver-export-btn');

        $btn.prop('disabled', true);
        $form.find('.sitessaver-result').hide();

        var destination = $form.find('[name=export_destination]:checked').val() || 'local';
        var cancelled   = false;

        sitessaverModal.open({
            title:    'Exporting Site',
            subtitle: 'Your site backup is being created. This may take a few minutes.',
            caution:  backgroundNote(destination),
            cautionTone: 'info',
            cancelable: true,
            onCancel: function () {
                cancelled = true;
                sitessaverModal.disableCancel('Cancelling...');
            }
        });

        var data = {
            include_db:          $form.find('[name=include_db]').is(':checked') ? 1 : 0,
            include_media:       $form.find('[name=include_media]').is(':checked') ? 1 : 0,
            include_plugins:     $form.find('[name=include_plugins]').is(':checked') ? 1 : 0,
            include_themes:      $form.find('[name=include_themes]').is(':checked') ? 1 : 0,
            export_destination:  destination
        };

        ajax('sitessaver_export', data, function (res) {
            var steps       = res.steps;
            var uid         = res.status.uid;
            var gdriveJob   = res.gdrive_job_id;
            var currentStep = 0;

            sitessaverModal.setSteps(steps.map(function (s) { return { id: s.id, label: s.label }; }));

            // The server spawned a background worker: the browser must NOT
            // run the steps itself, it just watches. This is what stops a
            // big backup from dying on a gateway 504: no request the browser
            // makes lasts longer than a status poll.
            if (res.background) {
                watchExportProgress({
                    $form:     $form,
                    $btn:      $btn,
                    uid:       uid,
                    gdriveJob: gdriveJob,
                    isCancelled: function () { return cancelled; }
                });
                return;
            }

            function finishExport(result) {
                sitessaverModal.completeSteps();
                sitessaverModal.done();
                setTimeout(function () {
                    sitessaverModal.close();
                    showResult($form, buildExportMessage(result), false);
                    $btn.prop('disabled', false);
                }, 800);
            }

            function runNextStep() {
                if (cancelled) {
                    ajax('sitessaver_cancel_export', { uid: uid }, function () {
                        sitessaverModal.close();
                        showError($form, errorFor('export_cancelled'));
                        $btn.prop('disabled', false);
                    });
                    return;
                }

                if (currentStep >= steps.length) {
                    ajax('sitessaver_get_export_status', { uid: uid }, function (finalRes) {
                        finishExport(finalRes.status.result);
                    });
                    return;
                }

                var step = steps[currentStep];
                sitessaverModal.setActiveStep(currentStep);

                // A step flagged `poll` runs a long server-side transfer whose
                // real progress is reported separately. Show the START of its
                // range and let the poller fill the rest, instead of jumping
                // straight to the end percentage and freezing there.
                if (step.poll) {
                    sitessaverModal.disableCancel(uploadingNote(step.poll));
                    sitessaverModal.setProgress(step.from || 0, step.label);
                    startGdrivePolling(step);
                } else {
                    sitessaverModal.setProgress(step.pct, step.label);
                }

                ajax('sitessaver_export_step', { uid: uid, step_index: currentStep },
                    function (stepRes) {
                        stopGdrivePolling();
                        if (stepRes.success) {
                            // A Drive upload that hit the request deadline is
                            // NOT finished: re-run the SAME step, which resumes
                            // from the byte offset the server persisted.
                            if (stepRes.pending) {
                                runNextStep();
                                return;
                            }
                            currentStep++;
                            runNextStep();
                        } else {
                            handleExportError(stepRes);
                        }
                    },
                    function (err) {
                        stopGdrivePolling();
                        handleExportError(err);
                    }
                );
            }

            var gdrivePoll = null;

            function startGdrivePolling(step) {
                gdrivePoll = pollGdriveInto(sitessaverModal, gdriveJob, step, gdrivePoll);
            }

            function stopGdrivePolling() {
                gdrivePoll = stopPoll(gdrivePoll);
            }

            function handleExportError(err) {
                stopGdrivePolling();
                sitessaverModal.close();
                showError($form, (err && err.error) ? err.error : normalizeError(err, 'export_failed'), 'export_step');
                $btn.prop('disabled', false);
            }

            runNextStep();

        }, function (err) {
            sitessaverModal.close();
            showError($form, normalizeError(err, 'export_failed'), 'export_start');
            $btn.prop('disabled', false);
        });
    });


    // "Uploading to Google Drive... 57 of 61 MB". Sizes, not a second
    // percentage: the bar already shows one and two numbers that disagree
    // read as a bug.
    function gdriveLabel(base, job) {
        var sent  = Number(job && job.sent);
        var total = Number(job && job.total);
        if (!isFinite(sent) || !isFinite(total) || total <= 0 || sent <= 0 || sent >= total) return base;
        var mb = function (b) { return (b >= 10485760 ? Math.round(b / 1048576) : (b / 1048576).toFixed(1)) + ' MB'; };
        return base + ' ' + mb(sent).replace(' MB', '') + ' of ' + mb(total);
    }

    // ---- Live Google Drive upload progress ----
    //
    // A Drive upload runs inside ONE long export-step request, so the browser
    // gets nothing back until it finishes. GDrive::upload() records byte
    // progress in a transient as each chunk is accepted; polling that is what
    // makes the bar advance during the upload instead of sitting at 100%.
    //
    // Shared by the fresh-export and resume-export flows so they cannot drift.
    // Progress of a remote upload job. Google Drive has its own endpoint;
    // addon destinations (step.poll = their id) use the generic one.
    function remoteUploadStatus(poll, jobId, onOk, onFail) {
        if (!poll || poll === 'gdrive') {
            ajax('sitessaver_get_gdrive_upload_status', { job_id: jobId }, onOk, onFail);
        } else {
            ajax('sitessaver_remote_upload_status', { dest: poll, job_id: jobId }, onOk, onFail);
        }
    }

    function uploadingNote(poll) {
        return (!poll || poll === 'gdrive') ? 'Uploading to Drive...' : 'Uploading...';
    }

    function pollGdriveInto(modal, jobId, step, existing) {
        if (!jobId || existing) return existing;

        var from = step.from || 0;
        var to   = step.pct;
        var span = Math.max(0, to - from);
        var last = from;
        var handle;

        handle = setInterval(function () {
            remoteUploadStatus(step.poll, jobId, function (jobRes) {
                var uploaded = Number(jobRes.progress);
                if (!isFinite(uploaded)) return;

                // Map the upload's own 0-100 onto this step's slice of the bar.
                var overall = Math.round(from + (span * (uploaded / 100)));

                // Never go backwards: a retried chunk can re-report a lower
                // offset, and a bar that jumps back looks broken.
                if (overall < last) return;
                last = overall;

                // One percentage only (the bar's, on the right); the label
                // carries the upload's own progress as sizes instead.
                modal.setProgress(Math.min(overall, to), gdriveLabel(step.label, jobRes));
            });
        }, 1500);

        return handle;
    }

    function stopPoll(handle) {
        if (handle) clearInterval(handle);
        return null;
    }

    // Watch a server-side export that is running in a background worker.
    //
    // The browser's only job here is to poll: every request it makes is short,
    // so nothing it does can be killed by a gateway timeout no matter how big
    // the site is. All progress comes from the status transient the worker
    // refreshes as it goes.
    function watchExportProgress(opts) {
        var $form       = opts.$form;
        var $btn        = opts.$btn;
        var uid         = opts.uid;
        var gdriveJob   = opts.gdriveJob;
        var isCancelled = opts.isCancelled || function () { return false; };
        var onDone      = opts.onDone || function () {};
        var ended       = false;
        var driving     = false;
        var lastSince   = 0;

        // Some hosts stop every background request after ~30 s, however
        // short. When the server reports that its workers keep dying, this
        // tab runs the export's slices itself: one short request at a time,
        // each continuing from where the last one saved its place. The status
        // poll below keeps rendering progress and spots the end.
        function drive(retries) {
            if (ended || isCancelled()) return;
            ajax('sitessaver_export_step', { uid: uid, auto: 1 }, function (r) {
                if (ended) return;
                if (r && r.state && r.state !== 'running') return; // the poll shows the outcome
                setTimeout(function () { drive(0); }, r && r.busy ? 3000 : 150);
            }, function (err) {
                if (ended) return;
                // A step that failed for real marks the export as failed and
                // the poll shows that. Anything else (the host cut the request
                // off, a 503, a dropped connection) is retried: the work done
                // so far was saved. Keep going while the export still moves.
                if (err && err.state && err.state !== 'running') return;
                if (lastSince < 60) retries = 0;
                if (retries >= 8) return;
                setTimeout(function () { drive(retries + 1); }, 3000);
            });
        }

        var poll = setInterval(function () {
            if (isCancelled()) {
                clearInterval(poll); ended = true;
                ajax('sitessaver_cancel_export', { uid: uid }, function () {
                    sitessaverModal.close();
                    showError($form, errorFor('export_cancelled'));
                    $btn.prop('disabled', false);
                    onDone();
                });
                return;
            }

            ajax('sitessaver_get_export_status', { uid: uid }, function (s) {
                var state = (s.status && s.status.status) || '';
                lastSince = Number(s.seconds_since_update) || 0;

                if (s.takeover && !driving && state === 'running') {
                    driving = true;
                    drive(0);
                }

                if (state === 'error') {
                    clearInterval(poll); ended = true;
                    sitessaverModal.close();
                    showError($form, s.error ? normalizeError(s.error) : errorFor('export_failed', (s.status && s.status.message) || ''), 'export');
                    $btn.prop('disabled', false);
                    onDone();
                    return;
                }

                if (state === 'completed') {
                    clearInterval(poll); ended = true;
                    sitessaverModal.completeSteps();
                    sitessaverModal.done();
                    setTimeout(function () {
                        sitessaverModal.close();
                        showResult($form, buildExportMessage(s.status.result), false);
                        $btn.prop('disabled', false);
                        onDone();
                    }, 800);
                    return;
                }

                // The worker refreshes its heartbeat at least every 10s, even
                // mid-zip. A long silence means the process is gone, so report
                // it instead of spinning a progress bar forever.
                if (s.stalled) {
                    clearInterval(poll); ended = true;
                    sitessaverModal.close();
                    showError($form, s.error ? normalizeError(s.error)
                        : errorFor('export_stalled', 'No progress for ' + s.seconds_since_update + 's'), 'export');
                    $btn.prop('disabled', false);
                    onDone();
                    return;
                }

                // During the Drive upload the byte-level job transient is a
                // far better progress signal than the coarse step table.
                if (s.poll) {
                    sitessaverModal.setActiveStep(s.step_index);
                    sitessaverModal.disableCancel(uploadingNote(s.poll));
                    remoteUploadStatus(s.poll, gdriveJob, function (jobRes) {
                        var uploaded = Number(jobRes.progress);
                        var from     = s.step_from || 0;
                        var span     = Math.max(0, s.step_pct - from);
                        var overall  = isFinite(uploaded) ? Math.round(from + span * (uploaded / 100)) : from;
                        sitessaverModal.setProgress(Math.min(overall, s.step_pct), gdriveLabel(s.step_label, jobRes));
                    }, function () {
                        sitessaverModal.setProgress(s.step_from || 0, s.step_label);
                    });
                    return;
                }

                var label = s.step_label;
                var d = s.detail || {};
                if (d.note === 'copy-large' && d.file && d.size) {
                    // One big file: show its name and how much of it is done,
                    // so a long copy reads as progress, not a freeze.
                    var mb = function (b) { return Math.round(b / 1048576) + ' MB'; };
                    label += ' ' + String(d.file).split('/').pop() + ' (' + mb(d.copied || d.done || 0) + ' of ' + mb(d.size) + ')';
                } else if (d.note && String(d.note).indexOf('db:') === 0) {
                    label += ' ' + String(d.note).slice(3) + (d.done ? ' (' + d.done + ' rows)' : '');
                } else if (d.note === 'zip-large' && d.done) {
                    label += ' (' + Math.round(d.done / 1048576) + ' MB of a large file)';
                } else if (d.done && d.note !== 'zip-finalizing' && d.note !== 'cleanup') {
                    label += ' (' + d.done + ' files)';
                }
                sitessaverModal.setActiveStep(s.step_index);
                sitessaverModal.setProgress(s.step_pct, label);
            }, function () {
                // One failed poll is not fatal; the worker keeps running
                // regardless. Try again on the next tick.
            });
        }, 2000);

        return poll;
    }

    // Result text for a finished export. Shared by the watcher, the
    // step-runner and the resume flow so all three report identically.
    function buildExportMessage(result) {
        if (!result) return SS.strings.done;

        var dest = result.destination || 'local';
        var msg  = '';

        var keepsLocal = dest === 'local' || dest === 'both' || /\+local$/.test(dest || '');
        if (keepsLocal && result.file) {
            var dlUrl = SS.ajaxUrl + '?action=sitessaver_download_backup&file=' + encodeURIComponent(result.file) + '&nonce=' + SS.downloadNonce;
            msg += escapeHtml(SS.strings.done) + ' ' + escapeHtml(result.file) + ' (' + escapeHtml(result.size) + ')<br><br>';
            msg += '<a href="' + dlUrl + '" class="sitessaver-download-link" target="_blank"><i class="ri-download-2-line"></i> Download backup</a>';
        }

        // Reply without a `remotes` list: Google Drive only.
        if (!result.remotes && (dest === 'gdrive' || dest === 'both') && result.gdrive) {
            if (msg) msg += '<br><br>';
            if (result.gdrive.success) {
                msg += '<i class="ri-google-line"></i> ' + escapeHtml(result.gdrive.message || 'Uploaded to Google Drive.');
                if (safeUrl(result.gdrive_folder_url)) {
                    msg += ' <a href="' + escapeHtml(result.gdrive_folder_url) + '" target="_blank" rel="noopener"><i class="ri-external-link-line"></i> Open Drive folder</a>';
                }
            } else {
                msg += '<span style="color:var(--sitessaver-danger)"><i class="ri-error-warning-line"></i> Google Drive upload failed: ' + escapeHtml(result.gdrive.message || 'Unknown error') + '</span>';
            }
        }

        // Every remote (Google Drive included) when the server sends the list.
        (result.remotes || []).forEach(function (r) {
            if (!r) return;
            if (msg) msg += '<br><br>';
            var label = escapeHtml(r.label || r.id);
            var icon  = r.id === 'gdrive' ? 'ri-google-line' : 'ri-cloud-line';
            if (r.success) {
                msg += '<i class="' + icon + '"></i> ' + escapeHtml(r.message || ('Uploaded to ' + (r.label || r.id) + '.'));
                if (safeUrl(r.folder_url)) {
                    msg += ' <a href="' + escapeHtml(r.folder_url) + '" target="_blank" rel="noopener"><i class="ri-external-link-line"></i> Open ' + label + ' folder</a>';
                }
            } else {
                msg += '<span style="color:var(--sitessaver-danger)"><i class="ri-error-warning-line"></i> ' + label + ' upload failed: ' + escapeHtml(r.message || 'Unknown error') + '</span>';
            }
        });

        return msg || SS.strings.done;
    }


    // ---------- IMPORT (upload) ----------

    var $dropZone = $('#sitessaver-drop-zone');
    if ($dropZone.length) {
        $dropZone.on('dragover', function(e) {
            e.preventDefault();
            $(this).css({ 'border-color': 'var(--sitessaver-primary)', 'background': 'rgba(var(--sitessaver-primary-rgb), 0.05)' });
        });

        $dropZone.on('dragleave drop', function(e) {
            e.preventDefault();
            $(this).css({ 'border-color': 'var(--sitessaver-border)', 'background': 'transparent' });
        });

        $dropZone.on('drop', function(e) {
            var files = e.originalEvent.dataTransfer.files;
            if (files.length > 0) {
                handleImportFile(files[0]);
            }
        });

        $dropZone.on('click', function(e) {
            if ($(e.target).closest('button, input').length) return;
            $('#sitessaver-import-file').click();
        });
    }

    $('#sitessaver-select-file').on('click', function (e) {
        e.preventDefault();
        $('#sitessaver-import-file').click();
    });

    $('#sitessaver-import-file').on('change', function () {
        if (this.files.length > 0) {
            handleImportFile(this.files[0]);
        }
    });

    function generateUploadId() {
        var chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
        var id = '';
        var bytes = null;
        // The id names the folder the half-uploaded archive sits in, so it
        // comes from the browser's cryptographic generator when there is one.
        if (window.crypto && window.crypto.getRandomValues) {
            bytes = new Uint8Array(16);
            window.crypto.getRandomValues(bytes);
        }
        for (var i = 0; i < 16; i++) {
            var r = bytes ? bytes[i] % chars.length : Math.floor(Math.random() * chars.length);
            id += chars.charAt(r);
        }
        return id;
    }

    function handleImportFile(file) {
        if (!file.name.toLowerCase().endsWith('.zip')) {
            sitessaverNotify.error('Only ZIP files are accepted. Pick the .zip archive produced by an export.', {
                title: 'Unsupported file'
            });
            // Clear the picker so re-choosing the same bad file still fires
            // a change event and the user sees the message again.
            $('#sitessaver-import-file').val('');
            return;
        }

        sitessaverNotify.confirm({
            tone: 'danger',
            title: 'Restore this backup?',
            message: SS.strings.confirmRestore,
            confirmText: 'Yes, restore',
            cancelText: 'Cancel',
            onCancel: function () {
                $('#sitessaver-import-file').val('');
            },
            onConfirm: function () {
                startImportUpload(file);
            }
        });
    }

    function startImportUpload(file) {
        var $form        = $('.sitessaver-wrap');
        // Each piece must fit the server's upload limit with room for the
        // rest of the request: at most 2 MB, at least 256 KB.
        var uploadLimit  = parseInt(SS.maxUploadSize, 10) || 0;
        var chunkSize    = 2 * 1024 * 1024;
        if (uploadLimit > 0) {
            chunkSize = Math.min(chunkSize, Math.max(256 * 1024, uploadLimit - 64 * 1024));
        }
        var totalChunks  = Math.ceil(file.size / chunkSize);
        var uploadId     = generateUploadId();
        var currentChunk = 0;
        var cancelled    = false;
        var activeXhr    = null;
        var attempt      = 0;
        var MAX_ATTEMPTS = 5;

        $form.find('.sitessaver-result').hide();

        sitessaverModal.open({
            title:    'Importing Backup',
            subtitle: 'Uploading your backup file. Please wait.',
            caution:  'Do not close this tab or navigate away. Cancelling during upload will discard the file.',
            cancelable: true,
            onCancel: function () {
                cancelled = true;
                if (activeXhr) activeXhr.abort();
                ajax('sitessaver_cleanup_chunks', { upload_id: uploadId });
                sitessaverModal.close();
                showError($form, errorFor('import_cancelled'));
            }
        });

        sitessaverModal.setProgress(0, 'Uploading');

        function sendNextChunk() {
            if (cancelled) return;

            var start    = currentChunk * chunkSize;
            var end      = Math.min(start + chunkSize, file.size);
            var formData = new FormData();
            formData.append('action', 'sitessaver_upload_chunk');
            formData.append('nonce', SS.nonce);
            formData.append('chunk', file.slice(start, end));
            formData.append('chunk_index', currentChunk);
            formData.append('total_chunks', totalChunks);
            formData.append('total_size', file.size);
            formData.append('filename', file.name);
            formData.append('upload_id', uploadId);

            activeXhr = $.ajax({
                url: SS.ajaxUrl,
                type: 'POST',
                data: formData,
                processData: false,
                contentType: false,
                dataType: 'json',
                timeout: 180000,
                success: function (res) {
                    if (cancelled) return;
                    if (res && res.success) {
                        attempt = 0;
                        afterChunk(res.data || {});
                    } else {
                        var data = (res && res.data) || {};
                        // Out-of-order: the server tells us where it is.
                        if (typeof data.next_index === 'number') {
                            goToChunk(data.next_index);
                            return;
                        }
                        failUpload(normalizeError(data, 'upload_failed'));
                    }
                },
                error: function (xhr, status) {
                    if (cancelled || status === 'abort') return;
                    var body = xhr.responseJSON;
                    if (xhr.status === 409 && body && body.data && typeof body.data.next_index === 'number') {
                        goToChunk(body.data.next_index);
                        return;
                    }
                    // A real answer from our own code (validation, disk
                    // full): retrying won't change it.
                    if (body && body.data && body.data.title) {
                        failUpload(normalizeError(body.data));
                        return;
                    }
                    if (xhr.status === 403) {
                        failUpload(errorFor('upload_page_outdated', 'HTTP 403 on chunk ' + currentChunk + ' (nonce or session expired)'));
                        return;
                    }
                    // The server refuses a request this big: a retry cannot help.
                    if (xhr.status === 413) {
                        failUpload(errorFromXhr(xhr, status, 'chunk ' + (currentChunk + 1) + '/' + totalChunks));
                        return;
                    }
                    retryChunk(errorFromXhr(xhr, status, 'chunk ' + (currentChunk + 1) + '/' + totalChunks));
                }
            });
        }

        function afterChunk(data) {
            if (data.assembled && data.assembled_file) {
                sitessaverModal.setProgress(100, 'Uploading');
                startRestoration(data.assembled_file);
                return;
            }
            if (data.assembling) {
                finishUpload();
                return;
            }
            currentChunk = typeof data.next_index === 'number' ? data.next_index : currentChunk + 1;
            sitessaverModal.setProgress(Math.min(99, Math.round((currentChunk / totalChunks) * 100)), 'Uploading');
            goToChunk(currentChunk);
        }

        // Every chunk is on the server: it only has to join them.
        function goToChunk(index) {
            currentChunk = index;
            if (currentChunk >= totalChunks) {
                finishUpload();
                return;
            }
            sendNextChunk();
        }

        // A large backup takes the server more than one request to join;
        // keep asking until it is ready.
        function finishUpload() {
            if (cancelled) return;
            sitessaverModal.setProgress(99, 'Preparing the backup');
            activeXhr = $.ajax({
                url: SS.ajaxUrl,
                type: 'POST',
                data: { action: 'sitessaver_upload_finish', nonce: SS.nonce, upload_id: uploadId },
                dataType: 'json',
                timeout: 180000,
                success: function (res) {
                    if (cancelled) return;
                    var data = (res && res.data) || {};
                    if (res && res.success) {
                        attempt = 0;
                        if (data.assembled && data.assembled_file) {
                            afterChunk(data);
                        } else {
                            setTimeout(finishUpload, 1000);
                        }
                        return;
                    }
                    failUpload(normalizeError(data, 'upload_failed'));
                },
                error: function (xhr, status) {
                    if (cancelled || status === 'abort') return;
                    var body = xhr.responseJSON;
                    if (xhr.status === 409 && body && body.data && typeof body.data.next_index === 'number' && body.data.next_index < totalChunks) {
                        goToChunk(body.data.next_index);
                        return;
                    }
                    if (body && body.data && body.data.title) {
                        failUpload(normalizeError(body.data));
                        return;
                    }
                    retryChunk(errorFromXhr(xhr, status, 'joining the upload'));
                }
            });
        }

        // Network blip or a gateway error: ask the server where the upload
        // actually stands before doing anything. The chunk may have been
        // written and only the reply lost. Never delete what's there while
        // we're still trying.
        function retryChunk(err) {
            attempt++;
            if (attempt > MAX_ATTEMPTS) {
                err.code = 'upload_interrupted';
                failUpload($.extend(errorFor('upload_interrupted'), { detail: err.detail }));
                return;
            }
            var wait = Math.min(30, Math.pow(2, attempt)) * 1000;
            sitessaverModal.setProgress(Math.round((currentChunk / totalChunks) * 100), 'Connection problem, retrying (' + attempt + '/' + MAX_ATTEMPTS + ')...');

            setTimeout(function () {
                if (cancelled) return;
                ajax('sitessaver_upload_status', { upload_id: uploadId }, function (st) {
                    if (cancelled) return;
                    if (st.assembled_file) {
                        afterChunk({ assembled: true, assembled_file: st.assembled_file });
                        return;
                    }
                    goToChunk(st.received);
                }, function () {
                    // Status unreachable too. Resend the same chunk;
                    // the server ignores it if it already has it.
                    goToChunk(currentChunk);
                });
            }, wait);
        }

        function failUpload(err) {
            ajax('sitessaver_cleanup_chunks', { upload_id: uploadId });
            sitessaverModal.close();
            showError($form, err, 'upload');
        }

        function startRestoration(filename) {
            sitessaverModal.disableCancel('Restoring, cannot cancel');
            $('#sitessaver-pm-title').text('Restoring Site');
            $('#sitessaver-pm-subtitle').text('Database and files are being restored. This cannot be interrupted.');
            $('#sitessaver-pm-caution').text('Keep this tab open until the restore finishes. If it does close, the restore carries on on the server.');
            runRestore({ file: filename }, $form, function (res) {
                showResult($form, escapeHtml(res.message || SS.strings.done), false);
            });
        }

        sendNextChunk();
    }


    // ---------- RESTORE ----------
    //
    // The restore runs on the server in the background (Restore_Job). The
    // browser starts it, then only asks "how's it going?" every couple of
    // seconds. No request lasts long, so a web server's 60-second limit can
    // no longer cut the restore off or hide its outcome. If the host blocks
    // background requests, the browser runs the restore itself but STILL
    // follows it through the status poll, ignoring whatever the long request
    // returns.

    function runRestore(source, $form, onSuccessExtra) {
        sitessaverModal.setSteps(SS.importPhases || []);
        sitessaverModal.setIndeterminate(source.gdrive_file_id ? 'Downloading from Google Drive...'
            : (source.remote_file_id ? 'Downloading from ' + (source.remote_label || 'cloud storage') + '...' : 'Preparing restore...'));

        ajax('sitessaver_restore_start', source, function (job) {
            followRestore(job, $form, onSuccessExtra);
        }, function (err) {
            sitessaverModal.close();
            showError($form, normalizeError(err, 'restore_failed_early'), 'restore_start');
        });
    }

    function followRestore(job, $form, onSuccessExtra) {
        var inlineStarted = false;
        var misses        = 0;
        var finished      = false;
        var poll;

        // The restore runs in slices. When background requests do not
        // survive on this host, this tab asks for one slice after another;
        // each continues where the last saved its place. The outcome still
        // comes from the status poll.
        var driveFails = 0;
        function runSlice() {
            if (finished) return;
            $.ajax({
                url: SS.ajaxUrl,
                type: 'POST',
                dataType: 'json',
                data: { action: 'sitessaver_restore_run', job: job.job, token: job.token },
                timeout: 120000,
                success: function (res) {
                    driveFails = 0;
                    var d = (res && res.data) || {};
                    if (finished || (d.state && d.state !== 'running' && d.state !== 'queued')) return;
                    setTimeout(runSlice, d.busy ? 3000 : 200);
                },
                error: function () {
                    // Cut off by the host mid-slice: the work it saved is kept.
                    driveFails++;
                    if (!finished && driveFails < 40) setTimeout(runSlice, 3000);
                }
            });
        }
        function runInline() {
            if (inlineStarted) return;
            inlineStarted = true;
            runSlice();
        }

        if (!job.background) runInline();

        function finish() {
            finished = true;
            clearInterval(poll);
        }

        function tick() {
            if (finished) return;
            $.ajax({
                url: SS.ajaxUrl,
                type: 'POST',
                dataType: 'json',
                timeout: 30000,
                data: { action: 'sitessaver_restore_status', job: job.job, token: job.token },
                success: function (res) {
                    if (finished) return;
                    if (!res || !res.success) { miss(); return; }
                    misses = 0;
                    var s = res.data;

                    if ((s.status === 'queued' && s.not_started) || s.drive) runInline();

                    if (s.phase && s.phase !== 'queued' && s.phase !== 'download' && s.phase !== 'done') {
                        sitessaverModal.setActiveStep(s.phase);
                    }
                    if (s.label && s.status !== 'completed') sitessaverModal.setIndeterminate(s.label);

                    if (s.status === 'completed') {
                        finish();
                        sitessaverModal.completeSteps();
                        sitessaverModal.done();
                        setTimeout(function () {
                            sitessaverModal.close();
                            if (onSuccessExtra) onSuccessExtra(s.result || {});
                            showRestoreCompleteModal(s.result || {});
                        }, 800);
                    } else if (s.status === 'failed') {
                        finish();
                        sitessaverModal.close();
                        showError($form, normalizeError(s.error, 'restore_failed'), 'restore');
                    }
                },
                error: function () { miss(); }
            });
        }

        // The site is mid-swap; a handful of failed polls is normal. Only
        // give up after ~3 minutes without a single answer.
        function miss() {
            misses++;
            if (misses >= 90) {
                finish();
                sitessaverModal.close();
                showError($form, errorFor('server_timeout', 'Restore status unreachable for ' + misses + ' polls (job ' + job.job + ')'), 'restore_poll');
            }
        }

        poll = setInterval(tick, 2000);
        tick();
    }

    $(document).on('click', '.sitessaver-restore-btn', function () {
        var file  = $(this).data('file');
        var $form = $('.sitessaver-wrap');

        sitessaverNotify.confirm({
            tone: 'danger',
            title: 'Restore this backup?',
            message: SS.strings.confirmRestore,
            confirmText: 'Yes, restore',
            cancelText: 'Cancel',
            onConfirm: function () { doRestore(file, $form); }
        });
    });

    function doRestore(file, $form) {
        $form.find('.sitessaver-result').hide();
        sitessaverModal.open({
            title:      'Restoring Site',
            subtitle:   'Database and files are being restored. Please wait.',
            caution:    'Keep this tab open until the restore finishes. If it does close, the restore carries on on the server.',
            cancelable: false
        });
        runRestore({ file: file }, $form);
    }


    // ---------- LABELS ----------

    $(document).on('click', '.sitessaver-label-btn', function () {
        var file    = $(this).data('file');
        var current = $.trim($(this).closest('tr').find('.cell-label').text() || '');
        // The cell renders an em dash as the empty-state placeholder; never
        // seed that into the input as if it were a real label.
        if (current === '\u2014') current = '';

        sitessaverNotify.prompt({
            title: 'Label this backup',
            message: 'Give this backup a short name so it is easy to recognise later.',
            confirmText: 'Save label',
            input: {
                label: 'Label',
                value: current,
                placeholder: 'e.g. Before theme update'
            },
            onConfirm: function (label) {
                ajax('sitessaver_add_label', { file: file, label: label }, function () {
                    // Reload so the table reflects the stored label. The toast
                    // is shown by the post-reload flash, see sitessaverFlash below.
                    sitessaverFlash('success', 'Label saved.');
                    location.reload();
                }, function (err) {
                    sitessaverNotify.error(err.message || SS.strings.error);
                });
            }
        });
    });


    // ---------- DELETE ----------

    $(document).on('click', '.sitessaver-delete-btn', function () {
        var file       = $(this).data('file');
        var dependents = parseInt($(this).data('dependents'), 10) || 0;

        // Deleting a full backup that incrementals were built on top of does
        // not just remove one file. It makes every one of those incrementals
        // unrestorable. Say so plainly instead of discovering it at restore.
        var message = 'The backup file "' + file + '" will be permanently removed from this server. This cannot be undone.';
        if (dependents > 0) {
            message = 'The backup file "' + file + '" is the full backup that ' + dependents +
                ' incremental backup' + (dependents === 1 ? '' : 's') + ' build' + (dependents === 1 ? 's' : '') +
                ' on. Deleting it leaves ' + (dependents === 1 ? 'that backup' : 'those backups') +
                ' impossible to restore. This cannot be undone.';
        }

        sitessaverNotify.confirm({
            tone: 'danger',
            title: dependents > 0 ? 'Delete this backup and break its chain?' : 'Delete this backup?',
            message: message,
            confirmText: 'Delete backup',
            cancelText: 'Keep it',
            onConfirm: function () {
                ajax('sitessaver_delete_backup', { file: file }, function () {
                    sitessaverFlash('success', 'Backup deleted.');
                    location.reload();
                }, function (err) {
                    sitessaverNotify.error(err.message || SS.strings.error);
                });
            }
        });
    });


    // ---------- SCHEDULE ----------

    // Keep the card's selected styling in step with its checkbox.
    $(document).on('change', '.sitessaver-frequency-option input[type=checkbox]', function () {
        $(this).closest('.sitessaver-frequency-option').toggleClass('is-selected', this.checked);
    });

    // Reveal a dependent block only while its controlling radio is chosen.
    // Declared on the element as data-sitessaver-when="field=value" so the markup
    // is the one place that says what depends on what.
    function sitessaverSyncConditionals($scope) {
        $scope.find('[data-sitessaver-when]').each(function () {
            var parts = String($(this).data('sitessaver-when')).split('=');
            var field = parts[0];
            var want  = parts.slice(1).join('=');
            var have  = $scope.find('[name="' + field + '"]:checked').val();

            $(this).toggle(have === want);
        });
    }

    var $scheduleForm = $('#sitessaver-schedule-form');
    if ($scheduleForm.length) {
        sitessaverSyncConditionals($scheduleForm);
        $scheduleForm.on('change', 'input[type=radio]', function () {
            sitessaverSyncConditionals($scheduleForm);
        });
    }

    $(document).on('submit', '#sitessaver-schedule-form', function (e) {
        e.preventDefault();
        var $form = $(this);

        var enabled = $form.find('[name=enabled]').is(':checked');

        // Multiple frequencies may be active at once, so collect them all.
        var frequencies = $form.find('[name="frequencies[]"]:checked').map(function () {
            return this.value;
        }).get();

        if (enabled && frequencies.length === 0) {
            sitessaverNotify.warning('Choose at least one backup frequency before enabling the schedule.', {
                title: 'No frequency selected'
            });
            return;
        }

        var data = {
            enabled: enabled ? 1 : 0,
            // jQuery serialises an array under this key as frequencies[]=...,
            // which is what the PHP handler reads.
            frequencies: frequencies,
            retention: $form.find('[name=retention]').val(),
            backup_mode: $form.find('[name=backup_mode]:checked').val() || 'full',
            full_every: $form.find('[name=full_every]').val(),
            change_detection: $form.find('[name=change_detection]').val(),
            include_db: $form.find('[name=include_db]').is(':checked') ? 1 : 0,
            include_media: $form.find('[name=include_media]').is(':checked') ? 1 : 0,
            include_plugins: $form.find('[name=include_plugins]').is(':checked') ? 1 : 0,
            include_themes: $form.find('[name=include_themes]').is(':checked') ? 1 : 0,
            storage_local: $form.find('[name=storage_local]').is(':checked') ? 1 : 0,
            storage_gdrive: $form.find('[name=storage_gdrive]').is(':checked') ? 1 : 0,
            storage_remotes: $form.find('[name="storage_remotes[]"]:checked').map(function () { return this.value; }).get(),
            notify_email: $form.find('[name=notify_email]').val()
        };

        var $btn = $form.find('button[type=submit]').prop('disabled', true);

        ajax('sitessaver_save_schedule', data, function (res) {
            // Reload so "Next run in ...", the per-frequency last-run lines,
            // and the cron health banners reflect what was just written.
            sitessaverFlash('success', res.message || SS.strings.done);
            location.reload();
        }, function (err) {
            $btn.prop('disabled', false);
            sitessaverNotify.error(err.message || SS.strings.error);
        });
    });


    // ---------- SERVER CRON PANEL ----------

    // Hosting-panel vs crontab setup tabs.
    $(document).on('click', '.sitessaver-setup-tab', function () {
        var $tab = $(this);
        var id   = $tab.data('setup-target');

        $tab.addClass('is-active').siblings('.sitessaver-setup-tab').removeClass('is-active');
        $('.sitessaver-setup-body').removeClass('is-active');
        $('#' + id).addClass('is-active');
    });

    // The per-field schedule boxes have no button of their own; clicking one
    // copies it, which is the only thing anyone wants to do with a read-only
    // field showing a single character.
    $(document).on('click', '.sitessaver-cron-field-input', function () {
        var $input = $(this);
        $input.trigger('select');

        function flash() {
            $input.addClass('is-copied');
            setTimeout(function () { $input.removeClass('is-copied'); }, 900);
        }

        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText($input.val()).then(flash, function () {});
        } else {
            try { document.execCommand('copy'); flash(); } catch (e) {}
        }
    });

    $(document).on('click', '.sitessaver-copy-btn', function () {
        var $btn    = $(this);
        var $target = $($btn.data('copy-target'));
        if (!$target.length) return;

        var text = $target.val();

        function done() {
            var original = $btn.html();
            $btn.html('<i class="ri-checkbox-circle-line"></i> Copied');
            setTimeout(function () { $btn.html(original); }, 1600);
            sitessaverNotify.success('Copied to clipboard.', { duration: 2500, title: null });
        }

        function fallback() {
            // execCommand is deprecated but remains the only option on plain
            // HTTP admin panels, where navigator.clipboard is undefined.
            $target.trigger('focus');
            $target[0].setSelectionRange(0, text.length);
            var ok = false;
            try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
            if (ok) {
                done();
            } else {
                sitessaverNotify.warning('Could not copy automatically. Select the text and copy it manually.');
            }
        }

        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(done, fallback);
        } else {
            fallback();
        }
    });

    $(document).on('click', '#sitessaver-regenerate-cron-key', function () {
        var $btn = $(this);

        sitessaverNotify.confirm({
            tone: 'warning',
            title: 'Generate a new trigger URL?',
            message: 'The current URL stops working immediately. Any server cron or uptime monitor using it must be updated with the new URL, or your scheduled backups will stop running.',
            confirmText: 'Generate new URL',
            cancelText: 'Cancel',
            onConfirm: function () {
                $btn.prop('disabled', true);
                ajax('sitessaver_regenerate_cron_key', {}, function (res) {
                    sitessaverFlash('success', res.message || 'New trigger URL generated.');
                    location.reload();
                }, function (err) {
                    $btn.prop('disabled', false);
                    sitessaverNotify.error(err.message || SS.strings.error);
                });
            }
        });
    });

    $(document).on('click', '#sitessaver-run-schedule-now', function () {
        var $btn = $(this);

        sitessaverNotify.confirm({
            title: 'Run a backup now?',
            message: 'This runs the scheduled backup immediately using the settings saved above, so you can confirm the schedule works without waiting for the next run.',
            confirmText: 'Run backup',
            cancelText: 'Cancel',
            onConfirm: function () {
                $btn.prop('disabled', true);

                sitessaverModal.open({
                    title:      'Running scheduled backup',
                    subtitle:   'Creating a backup with your saved schedule settings.',
                    caution:    'Do not close this tab while the backup is being created.',
                    cancelable: false
                });
                sitessaverModal.setIndeterminate('Backing up your site...');

                ajax('sitessaver_run_schedule_now', {}, function (res) {
                    sitessaverModal.done();
                    setTimeout(function () {
                        sitessaverModal.close();
                        $btn.prop('disabled', false);
                        sitessaverFlash('success', res.message || SS.strings.done);
                        location.reload();
                    }, 800);
                }, function (err) {
                    sitessaverModal.close();
                    $btn.prop('disabled', false);
                    sitessaverNotify.error(err.message || SS.strings.error, { title: 'Backup failed' });
                });
            }
        });
    });


    // ---------- SETTINGS ----------

    $(document).on('submit', '#sitessaver-settings-form', function (e) {
        e.preventDefault();
        var $btn = $(this).find('button[type=submit]').prop('disabled', true);

        ajax('sitessaver_save_settings', { gdrive_folder_id: $(this).find('[name=gdrive_folder_id]').val() }, function (res) {
            $btn.prop('disabled', false);
            // No reload needed: nothing else on this page derives from the
            // folder ID, so a toast is less disruptive than a full refresh.
            sitessaverNotify.success(res.message || SS.strings.done);
        }, function (err) {
            $btn.prop('disabled', false);
            sitessaverNotify.error(err.message || SS.strings.error);
        });
    });


    // ---------- PLUGIN UPDATES ----------

    // Forces a fresh look at GitHub releases. Nothing is saved.
    $(document).on('click', '#sitessaver-check-update', function () {
        var $btn = $(this).prop('disabled', true).addClass('loading');

        ajax('sitessaver_check_update', {}, function (res) {
            $btn.prop('disabled', false).removeClass('loading');

            if (res.update) {
                // Reload so the section shows the "update available" state,
                // which is rendered on the server.
                sitessaverFlash('success', res.message);
                location.reload();
                return;
            }

            sitessaverNotify.success(res.message, { title: 'Up to date' });
        }, function (err) {
            $btn.prop('disabled', false).removeClass('loading');
            sitessaverNotify.error(err.message || SS.strings.error, { title: 'Update check failed' });
        });
    });

    // WordPress only hides a dismissed notice for this page load, so the
    // dismissal of the update banner is saved per version.
    $(document).on('click', '.sitessaver-update-notice .notice-dismiss', function () {
        var version = $(this).closest('.sitessaver-update-notice').data('version');
        ajax('sitessaver_dismiss_update_notice', { version: String(version) }, function () {}, function () {});
    });

    // ---------- EMAIL BRANDING ----------

    // Media picker for the notification email logo. wp.media is only enqueued
    // on the settings screen, so guard rather than assume it exists.
    var sitessaverLogoFrame;
    $(document).on('click', '#sitessaver-pick-logo', function () {
        var $input = $('#sitessaver-email-brand-form [name=logo_url]');

        if (typeof wp === 'undefined' || !wp.media) {
            sitessaverNotify.warning('The WordPress media library is not available on this screen. Paste the image URL instead.');
            return;
        }

        // Reuse one frame: reopening a fresh frame each click leaks listeners
        // and loses the previous selection.
        if (sitessaverLogoFrame) {
            sitessaverLogoFrame.open();
            return;
        }

        sitessaverLogoFrame = wp.media({
            title: 'Select email logo',
            button: { text: 'Use this image' },
            library: { type: 'image' },
            multiple: false
        });

        sitessaverLogoFrame.on('select', function () {
            var att = sitessaverLogoFrame.state().get('selection').first().toJSON();
            // Prefer a mid-size file: a 4000px original would be downscaled by
            // the client anyway and only bloats the message.
            var url = (att.sizes && att.sizes.medium && att.sizes.medium.url) || att.url;
            $input.val(url).trigger('change');
        });

        sitessaverLogoFrame.open();
    });

    function sitessaverBrandFormData($form) {
        return {
            enabled: $form.find('[name=enabled]').is(':checked') ? 1 : 0,
            logo_url: $form.find('[name=logo_url]').val(),
            accent: $form.find('[name=accent]').val(),
            from_name: $form.find('[name=from_name]').val(),
            from_email: $form.find('[name=from_email]').val(),
            support_url: $form.find('[name=support_url]').val(),
            footer_note: $form.find('[name=footer_note]').val()
        };
    }

    $(document).on('change', '#sitessaver-export-notify-form [name=notify_enabled]', function () {
        $('#sitessaver-export-notify-form .sitessaver-notify-email-row').prop('hidden', !this.checked);
    });

    $(document).on('submit', '#sitessaver-export-notify-form', function (e) {
        e.preventDefault();
        var $form = $(this);
        var $btn = $form.find('button[type=submit]').prop('disabled', true);
        ajax('sitessaver_save_export_notify', {
            notify_enabled: $form.find('[name=notify_enabled]').is(':checked') ? 1 : 0,
            notify_email: $form.find('[name=notify_email]').val()
        }, function (res) {
            $btn.prop('disabled', false);
            SS.adminEmail = res.email || '';
            sitessaverNotify.success(res.message || SS.strings.done);
        }, function (err) {
            $btn.prop('disabled', false);
            sitessaverNotify.error((err && err.message) || SS.strings.error);
        });
    });

    $(document).on('submit', '#sitessaver-email-brand-form', function (e) {
        e.preventDefault();
        var $form = $(this);
        var $btn = $form.find('button[type=submit]').prop('disabled', true);

        ajax('sitessaver_save_email_brand', sitessaverBrandFormData($form), function (res) {
            $btn.prop('disabled', false);
            sitessaverNotify.success(res.message || SS.strings.done);
            // The header badge reflects the HTML on/off state, so keep it in sync.
            var on = $form.find('[name=enabled]').is(':checked');
            $form.closest('.sitessaver-section').find('.sitessaver-section-header .badge')
                .toggleClass('badge-blue', on)
                .text(on ? 'HTML email on' : 'Plain text');
        }, function (err) {
            $btn.prop('disabled', false);
            sitessaverNotify.error(err.message || SS.strings.error);
        });
    });

    // Save first, then send: otherwise the test shows the last saved
    // branding and the user thinks their edits did nothing.
    $(document).on('click', '#sitessaver-send-test-email', function () {
        var $btn = $(this).prop('disabled', true).addClass('loading');
        var $form = $('#sitessaver-email-brand-form');
        var email = $btn.data('email');

        ajax('sitessaver_save_email_brand', sitessaverBrandFormData($form), function () {
            ajax('sitessaver_send_test_email', { email: email }, function (res) {
                $btn.prop('disabled', false).removeClass('loading');
                sitessaverNotify.success(res.message || 'Test email sent.', { title: 'Check your inbox' });
            }, function (err) {
                $btn.prop('disabled', false).removeClass('loading');
                sitessaverNotify.error(err.message || SS.strings.error, { title: 'Could not send' });
            });
        }, function (err) {
            $btn.prop('disabled', false).removeClass('loading');
            sitessaverNotify.error(err.message || SS.strings.error);
        });
    });



    // ---------- GOOGLE DRIVE ----------

    $(document).on('click', '#sitessaver-gdrive-disconnect', function () {
        sitessaverNotify.confirm({
            tone: 'warning',
            title: 'Disconnect Google Drive?',
            message: 'SitesSaver will stop uploading backups to Drive. Backups already stored there are not deleted, and you can reconnect at any time.',
            confirmText: 'Disconnect',
            cancelText: 'Stay connected',
            onConfirm: function () {
                ajax('sitessaver_gdrive_disconnect', {}, function () {
                    sitessaverFlash('success', 'Google Drive disconnected.');
                    location.reload();
                }, function (err) {
                    sitessaverNotify.error(err.message || SS.strings.error);
                });
            }
        });
    });

    $(document).on('click', '.sitessaver-gdrive-upload-btn', function () {
        var file = $(this).data('file');
        var $btn = $(this);
        var jobId = generateUploadId();
        var $wrap = $('#sitessaver-backups-page'); // Main container for progress UI
        
        if (!$wrap.length) $wrap = $('.sitessaver-wrap');

        $btn.prop('disabled', true).addClass('loading');
        
        updateProgress($wrap, 0, 'Preparing upload...');

        // Declared before the request so the completion handlers can stop the
        // poller below. Both callbacks fire asynchronously, well after the
        // assignment, so the reference is always live by then.
        var pollInterval;

        // Start the upload process (async on server)
        ajax('sitessaver_gdrive_upload', { file: file, job_id: jobId }, function (res) {
            // This will only return when the WHOLE upload is finished
            clearInterval(pollInterval);
            hideProgress($wrap);
            sitessaverNotify.success(res.message || 'Backup uploaded to Google Drive.', { title: 'Upload complete' });
            $btn.prop('disabled', false).removeClass('loading');
        }, function (err) {
            clearInterval(pollInterval);
            hideProgress($wrap);
            sitessaverNotify.error(err.message || SS.strings.error, { title: 'Upload failed' });
            $btn.prop('disabled', false).removeClass('loading');
        });

        // Start polling for progress
        pollInterval = setInterval(function() {
            ajax('sitessaver_get_gdrive_upload_status', { job_id: jobId }, function(res) {
                if (res.progress !== undefined) {
                    updateProgress($wrap, res.progress, 'Uploading to Drive: ' + res.progress + '%');
                    if (res.status === 'completed' || res.status === 'failed') {
                        clearInterval(pollInterval);
                        setTimeout(function() {
                            hideProgress($wrap);
                        }, 1000);
                    }
                }
            });
        }, 2000);
    });

    // Backups page stats: local counts are rendered by PHP; once the Drive
    // list arrives, add this site's Drive backups (a backup kept in both
    // places counts once) and show where they are.
    function fmtBytes(n) {
        if (!n) return '0 B';
        var u = ['B', 'KB', 'MB', 'GB', 'TB'], i = 0;
        while (n >= 1024 && i < u.length - 1) { n /= 1024; i++; }
        return (Math.round(n * 100) / 100) + ' ' + u[i]; // same as sitessaver_format_size()
    }

    function updateBackupStats(driveFiles, failed) {
        var $countSub = $('#sitessaver-stat-count-sub');
        if (!$countSub.length) return;
        var $sizeSub = $('#sitessaver-stat-size-sub');
        if (failed) {
            $countSub.addClass('is-error').text('Google Drive unavailable');
            $sizeSub.html('&nbsp;');
            return;
        }
        var local = [];
        try { local = JSON.parse($('#sitessaver-gdrive-files').attr('data-local') || '[]'); } catch (e) { local = []; }

        var seen = {}, count = 0, total = 0, localBytes = 0, driveBytes = 0, driveCount = 0;
        local.forEach(function (f) { seen[f.name] = true; count++; total += f.size; localBytes += f.size; });
        (driveFiles || []).forEach(function (f) {
            if (!f.own) return;
            driveCount++;
            driveBytes += Number(f.size_bytes) || 0;
            if (seen[f.name]) return;
            seen[f.name] = true; count++; total += Number(f.size_bytes) || 0;
        });

        $('#sitessaver-stat-count').text(count);
        $('#sitessaver-stat-size').text(fmtBytes(total));
        $countSub.removeClass('is-error').text(local.length + ' on server, ' + driveCount + ' on Google Drive');
        $sizeSub.text(fmtBytes(localBytes) + ' on server, ' + fmtBytes(driveBytes) + ' on Drive');

        var $empty = $('#sitessaver-local-empty p[data-drive-text]');
        if ($empty.length && driveCount > 0) $empty.text($empty.attr('data-drive-text'));
    }

    $(document).on('click', '#sitessaver-gdrive-refresh', function () {
        var $container = $('#sitessaver-gdrive-files');
        $container.html('<p style="padding: 24px; text-align: center;">Loading...</p>');

        ajax('sitessaver_gdrive_list', {}, function (res) {
            updateBackupStats(res.files || [], !!res.error);
            if (!res.files || res.files.length === 0) {
                $container.html('<p style="padding: 24px; text-align: center;">' + (res.error ? escapeHtml(res.error) : 'No backups found on Google Drive.') + '</p>');
                return;
            }

            var html = '<table class="sitessaver-table">';
            html += '<thead><tr><th>File</th><th>Size</th><th>Created</th><th style="text-align:right;">Actions</th></tr></thead><tbody>';
            res.files.forEach(function (f) {
                html += '<tr>';
                html += '<td><div class="cell-filename"><i class="ri-file-zip-line"></i> ' + escapeHtml(f.name) + (f.own === false ? ' <span class="badge badge-gray">Other site</span>' : '') + '</div></td>';
                html += '<td class="cell-meta">' + escapeHtml(f.size) + '</td>';
                html += '<td class="cell-meta">' + escapeHtml(f.created_h || f.created) + '</td>';
                html += '<td><div class="action-btns" style="justify-content:flex-end;">';
                html += '<button type="button" class="btn-icon sitessaver-gdrive-restore-btn" data-id="' + escapeHtml(f.id) + '" data-name="' + escapeHtml(f.name) + '" title="Restore from Drive"><i class="ri-history-line"></i></button>';
                html += '<button type="button" class="btn-icon sitessaver-gdrive-dl-btn" data-id="' + escapeHtml(f.id) + '" title="Download"><i class="ri-download-cloud-2-line"></i></button>';
                html += '<button type="button" class="btn-icon danger sitessaver-gdrive-delete-btn" data-id="' + escapeHtml(f.id) + '" title="Delete from Drive"><i class="ri-delete-bin-line"></i></button>';
                html += '</div></td>';
                html += '</tr>';
            });
            html += '</tbody></table>';

            $container.html(html);
        }, function (err) {
            updateBackupStats([], true);
            $container.html('<p style="padding: 24px; color: var(--sitessaver-danger); text-align: center;">' + escapeHtml(err.message || SS.strings.error) + '</p>');
        });
    });

    // Load the Drive list (and with it the stats) as soon as the page opens.
    $(function () {
        if ($('#sitessaver-gdrive-files[data-autoload]').length) {
            $('#sitessaver-gdrive-refresh').trigger('click');
        }
    });

    $(document).on('click', '#sitessaver-storage-notice-dismiss', function () {
        $('#sitessaver-storage-notice').remove();
        ajax('sitessaver_dismiss_storage_notice', {}, function () {}, function () {});
    });

    $(document).on('click', '.sitessaver-gdrive-dl-btn', function () {
        var id = $(this).data('id');
        var $btn = $(this);
        $btn.prop('disabled', true);

        ajax('sitessaver_gdrive_download', { file_id: id }, function (res) {
            sitessaverFlash('success', res.message || 'Backup downloaded from Google Drive.');
            location.reload();
        }, function (err) {
            sitessaverNotify.error(err.message || SS.strings.error, { title: 'Download failed' });
            $btn.prop('disabled', false);
        });
    });

    $(document).on('click', '.sitessaver-gdrive-restore-btn', function () {
        var $btn = $(this);
        var id   = $btn.data('id');
        var name = $btn.data('name') || 'this backup';

        sitessaverNotify.confirm({
            tone: 'danger',
            title: 'Restore from Google Drive?',
            message: 'SitesSaver will download "' + name + '" and overwrite your current site with it. This cannot be undone.',
            confirmText: 'Yes, restore',
            cancelText: 'Cancel',
            onConfirm: function () {
                $btn.prop('disabled', true);

                // The whole operation (download + extract + DB import + file
                // restore) runs in one request and cannot be interrupted, so
                // use the blocking progress modal rather than an inline bar
                // that can sit behind other page content.
                sitessaverModal.open({
                    title:      'Restoring from Google Drive',
                    subtitle:   'Downloading the backup and restoring your site. Please wait.',
                    caution:    'Keep this tab open until the restore finishes. If it does close, the restore carries on on the server.',
                    cancelable: false
                });
                runRestore({ gdrive_file_id: id }, $('.sitessaver-wrap'));
                $btn.prop('disabled', false);
            }
        });
    });

    $(document).on('click', '.sitessaver-gdrive-delete-btn', function () {
        var id = $(this).data('id');

        sitessaverNotify.confirm({
            tone: 'danger',
            title: 'Delete from Google Drive?',
            message: 'This backup will be permanently removed from your Google Drive. This cannot be undone.',
            confirmText: 'Delete backup',
            cancelText: 'Keep it',
            onConfirm: function () {
                ajax('sitessaver_gdrive_delete', { file_id: id }, function () {
                    sitessaverNotify.success('Backup deleted from Google Drive.');
                    $('#sitessaver-gdrive-refresh').trigger('click');
                }, function (err) {
                    sitessaverNotify.error(err.message || SS.strings.error);
                });
            }
        });
    });



    // ---------- ADDON DESTINATIONS (OneDrive, ...) ----------
    //
    // Same flows as the Google Drive block above, driven by data-dest so one
    // set of handlers serves every registered destination.

    $(document).on('click', '.sitessaver-remote-disconnect', function () {
        var dest  = $(this).data('dest');
        var label = $(this).data('label') || 'this storage';
        sitessaverNotify.confirm({
            tone: 'warning',
            title: 'Disconnect ' + label + '?',
            message: 'SitesSaver will stop uploading backups to ' + label + '. Backups already stored there are not deleted, and you can reconnect at any time.',
            confirmText: 'Disconnect',
            cancelText: 'Stay connected',
            onConfirm: function () {
                ajax('sitessaver_remote_disconnect', { dest: dest }, function () {
                    sitessaverFlash('success', label + ' disconnected.');
                    location.reload();
                }, function (err) {
                    sitessaverNotify.error(err.message || SS.strings.error);
                });
            }
        });
    });

    $(document).on('click', '.sitessaver-remote-upload-btn', function () {
        var $btn  = $(this);
        var dest  = $btn.data('dest');
        var label = $btn.data('label') || dest;
        var file  = $btn.data('file');
        var jobId = generateUploadId();
        var $wrap = $('#sitessaver-backups-page');
        if (!$wrap.length) $wrap = $('.sitessaver-wrap');

        $btn.prop('disabled', true).addClass('loading');
        updateProgress($wrap, 0, 'Preparing upload...');

        var pollInterval;
        ajax('sitessaver_remote_upload', { dest: dest, file: file, job_id: jobId }, function (res) {
            clearInterval(pollInterval);
            hideProgress($wrap);
            sitessaverNotify.success(res.message || ('Backup uploaded to ' + label + '.'), { title: 'Upload complete' });
            $btn.prop('disabled', false).removeClass('loading');
            $('.sitessaver-remote-refresh[data-dest="' + dest + '"]').trigger('click');
        }, function (err) {
            clearInterval(pollInterval);
            hideProgress($wrap);
            sitessaverNotify.error(err.message || SS.strings.error, { title: 'Upload failed' });
            $btn.prop('disabled', false).removeClass('loading');
        });

        pollInterval = setInterval(function () {
            remoteUploadStatus(dest, jobId, function (res) {
                if (res.progress !== undefined) {
                    updateProgress($wrap, res.progress, gdriveLabel('Uploading to ' + label, res));
                }
            });
        }, 2000);
    });

    $(document).on('click', '.sitessaver-remote-refresh', function () {
        var dest       = $(this).data('dest');
        var $container = $('.sitessaver-remote-files[data-dest="' + dest + '"]');
        var label      = $container.data('label') || dest;
        $container.html('<p style="padding: 24px; text-align: center;">Loading...</p>');

        ajax('sitessaver_remote_list', { dest: dest }, function (res) {
            if (!res.files || res.files.length === 0) {
                $container.html('<p style="padding: 24px; text-align: center;">' + (res.error ? escapeHtml(res.error) : 'No backups found on ' + escapeHtml(label) + '.') + '</p>');
                return;
            }
            var html = '<table class="sitessaver-table">';
            html += '<thead><tr><th>File</th><th>Size</th><th>Created</th><th style="text-align:right;">Actions</th></tr></thead><tbody>';
            res.files.forEach(function (f) {
                var attrs = ' data-dest="' + escapeHtml(dest) + '" data-label="' + escapeHtml(label) + '" data-id="' + escapeHtml(f.id) + '" data-name="' + escapeHtml(f.name) + '"';
                html += '<tr>';
                html += '<td><div class="cell-filename"><i class="ri-file-zip-line"></i> ' + escapeHtml(f.name) + (f.own === false ? ' <span class="badge badge-gray">Other site</span>' : '') + '</div></td>';
                html += '<td class="cell-meta">' + escapeHtml(f.size) + '</td>';
                html += '<td class="cell-meta">' + escapeHtml(f.created_h || f.created) + '</td>';
                html += '<td><div class="action-btns" style="justify-content:flex-end;">';
                html += '<button type="button" class="btn-icon sitessaver-remote-restore-btn"' + attrs + ' title="Restore"><i class="ri-history-line"></i></button>';
                html += '<button type="button" class="btn-icon sitessaver-remote-dl-btn"' + attrs + ' title="Download"><i class="ri-download-cloud-2-line"></i></button>';
                html += '<button type="button" class="btn-icon danger sitessaver-remote-delete-btn"' + attrs + ' title="Delete"><i class="ri-delete-bin-line"></i></button>';
                html += '</div></td></tr>';
            });
            html += '</tbody></table>';
            $container.html(html);
        }, function (err) {
            $container.html('<p style="padding: 24px; color: var(--sitessaver-danger); text-align: center;">' + escapeHtml(err.message || SS.strings.error) + '</p>');
        });
    });

    $(function () {
        $('.sitessaver-remote-files[data-autoload]').each(function () {
            $('.sitessaver-remote-refresh[data-dest="' + $(this).data('dest') + '"]').trigger('click');
        });
    });

    $(document).on('click', '.sitessaver-remote-dl-btn', function () {
        var $btn = $(this);
        $btn.prop('disabled', true);
        ajax('sitessaver_remote_download', { dest: $btn.data('dest'), file_id: $btn.data('id') }, function (res) {
            sitessaverFlash('success', res.message || ('Backup downloaded from ' + $btn.data('label') + '.'));
            location.reload();
        }, function (err) {
            sitessaverNotify.error(err.message || SS.strings.error, { title: 'Download failed' });
            $btn.prop('disabled', false);
        });
    });

    $(document).on('click', '.sitessaver-remote-restore-btn', function () {
        var $btn  = $(this);
        var label = $btn.data('label');
        var name  = $btn.data('name') || 'this backup';
        sitessaverNotify.confirm({
            tone: 'danger',
            title: 'Restore from ' + label + '?',
            message: 'SitesSaver will download "' + name + '" and overwrite your current site with it. This cannot be undone.',
            confirmText: 'Yes, restore',
            cancelText: 'Cancel',
            onConfirm: function () {
                sitessaverModal.open({
                    title:      'Restoring from ' + label,
                    subtitle:   'Downloading the backup and restoring your site. Please wait.',
                    caution:    'Keep this tab open until the restore finishes. If it does close, the restore carries on on the server.',
                    cancelable: false
                });
                runRestore({ remote: $btn.data('dest'), remote_file_id: $btn.data('id'), remote_label: label }, $('.sitessaver-wrap'));
            }
        });
    });

    $(document).on('click', '.sitessaver-remote-delete-btn', function () {
        var $btn  = $(this);
        var dest  = $btn.data('dest');
        var label = $btn.data('label');
        sitessaverNotify.confirm({
            tone: 'danger',
            title: 'Delete from ' + label + '?',
            message: 'This backup will be permanently removed from your ' + label + '. This cannot be undone.',
            confirmText: 'Delete backup',
            cancelText: 'Keep it',
            onConfirm: function () {
                ajax('sitessaver_remote_delete', { dest: dest, file_id: $btn.data('id') }, function () {
                    sitessaverNotify.success('Backup deleted from ' + label + '.');
                    $('.sitessaver-remote-refresh[data-dest="' + dest + '"]').trigger('click');
                }, function (err) {
                    sitessaverNotify.error(err.message || SS.strings.error);
                });
            }
        });
    });

    // ---------- ACTIVE-EXPORT DETECTION (opt-in resume, never auto-run) ----------

    function runExportLoop($form, uid, steps, startStep, gdriveJob) {
        var currentStep = startStep;
        var $btn        = $('#sitessaver-export-btn');
        var cancelled   = false;
        var gdrivePoll  = null;
        $btn.prop('disabled', true);

        sitessaverModal.open({
            title:      'Resuming Export',
            subtitle:   'Continuing your site backup from where it left off.',
            caution:    backgroundNote(),
            cautionTone: 'info',
            cancelable: true,
            onCancel: function () {
                cancelled = true;
                sitessaverModal.disableCancel('Cancelling...');
            }
        });
        sitessaverModal.setSteps(steps.map(function (s) { return { id: s.id, label: s.label }; }));
        sitessaverModal.setActiveStep(startStep);

        // Restart the server-side worker and go back to watching. Driving the
        // remaining steps from the browser is exactly what fails on a large
        // site: the 'zip' or Drive-upload step outlives the gateway timeout
        // and the resume dies the same way the original export did.
        ajax('sitessaver_resume_export', { uid: uid }, function (res) {
            if (res.background) {
                watchExportProgress({
                    $form:       $form,
                    $btn:        $btn,
                    uid:         uid,
                    gdriveJob:   gdriveJob,
                    isCancelled: function () { return cancelled; },
                    onDone:      function () { $('.sitessaver-resume-banner').remove(); }
                });
                return;
            }

            // Host blocks loopback requests, so fall back to the step runner.
            runNextStep();
        }, function () {
            runNextStep();
        });

        function runNextStep() {
            if (cancelled) {
                ajax('sitessaver_cancel_export', { uid: uid }, function () {
                    sitessaverModal.close();
                    $('.sitessaver-resume-banner').remove();
                    showError($form, errorFor('export_cancelled'));
                    $btn.prop('disabled', false);
                });
                return;
            }

            if (currentStep >= steps.length) {
                ajax('sitessaver_get_export_status', { uid: uid }, function (finalRes) {
                    sitessaverModal.completeSteps();
                    sitessaverModal.done();
                    setTimeout(function () {
                        sitessaverModal.close();
                        showResult($form, buildExportMessage((finalRes.status && finalRes.status.result) || {}), false);
                        $('.sitessaver-resume-banner').remove();
                        $btn.prop('disabled', false);
                    }, 800);
                });
                return;
            }

            var step = steps[currentStep];
            sitessaverModal.setActiveStep(currentStep);

            if (step.poll) {
                sitessaverModal.disableCancel(uploadingNote(step.poll));
                sitessaverModal.setProgress(step.from || 0, step.label);
                gdrivePoll = pollGdriveInto(sitessaverModal, gdriveJob, step, gdrivePoll);
            } else {
                sitessaverModal.setProgress(step.pct, step.label);
            }

            ajax('sitessaver_export_step', { uid: uid, step_index: currentStep }, function (stepRes) {
                gdrivePoll = stopPoll(gdrivePoll);
                if (stepRes.success) {
                    // Drive upload sliced by the request deadline. Repeat the
                    // same step, which resumes from the stored byte offset.
                    if (stepRes.pending) {
                        runNextStep();
                        return;
                    }
                    currentStep++;
                    runNextStep();
                } else {
                    sitessaverModal.close();
                    showError($form, stepRes.error ? normalizeError(stepRes.error) : normalizeError(stepRes, 'export_failed'), 'export_resume');
                    $btn.prop('disabled', false);
                }
            }, function (err) {
                gdrivePoll = stopPoll(gdrivePoll);
                sitessaverModal.close();
                showError($form, (err && err.error) ? normalizeError(err.error) : normalizeError(err, 'export_failed'), 'export_resume');
                $btn.prop('disabled', false);
            });
        }
    }

    // What the progress modal says about leaving the page. The export runs
    // on the server (worker chain, WP-Cron watchdog, server cron), so the
    // tab is a window onto it, not the engine.
    function backgroundNote(destination) {
        var drive  = destination === 'gdrive' || destination === 'both';
        var remote = !drive && destination && destination !== 'local';
        if (remote) {
            return SS.adminEmail
                ? 'You can close this page. The backup keeps running on your server, uploads to your cloud storage and we email ' + SS.adminEmail + ' when it is done.'
                : 'You can close this page. The backup keeps running on your server and uploads to your cloud storage.';
        }
        if (!SS.adminEmail) {
            return drive
                ? 'You can close this page. The backup keeps running on your server and uploads to Google Drive.'
                : 'You can close this page. The backup keeps running on your server.';
        }
        return drive
            ? 'You can close this page. The backup keeps running on your server, uploads to Google Drive and we email ' + SS.adminEmail + ' when it is done.'
            : 'You can close this page. The backup keeps running on your server, and we email ' + SS.adminEmail + ' when it is ready.';
    }

    // A backup that is still moving on its own: show it, offer to watch it.
    function showRunningBanner($form, res) {
        var steps       = res.steps;
        var uid         = res.status.uid;
        var currentStep = res.status.step_index;
        var stepLabel   = (steps[currentStep] && steps[currentStep].label) || 'Working';
        var started     = Number(res.status.start_time) || 0;
        var mins        = started ? Math.max(1, Math.round((Date.now() / 1000 - started) / 60)) : 0;

        var banner =
            '<div class="sitessaver-resume-banner sitessaver-result-card is-running" role="status">' +
                '<i class="ri-loader-4-line ri-spin" aria-hidden="true"></i>' +
                '<div class="sitessaver-banner-body">' +
                    '<strong class="sitessaver-banner-title">A backup is running in the background</strong>' +
                    '<span>' + (mins ? 'Started ' + mins + ' min ago. ' : '') + 'Now: ' + escapeHtml(stepLabel.replace(/(\.|\u2026)+$/, '')) +
                    '. It keeps going if you leave this page.</span>' +
                    '<div class="sitessaver-banner-actions">' +
                        '<button type="button" class="btn btn-primary sitessaver-watch-btn">Show progress</button>' +
                        '<button type="button" class="btn btn-outline sitessaver-discard-btn" style="color:var(--sitessaver-danger);border-color:var(--sitessaver-danger);">Cancel backup</button>' +
                    '</div>' +
                '</div>' +
            '</div>';

        $form.prepend(banner);
        var $btn = $('#sitessaver-export-btn').prop('disabled', true);

        $form.on('click', '.sitessaver-watch-btn', function () {
            $('.sitessaver-resume-banner').remove();
            var cancelled = false;
            sitessaverModal.open({
                title:       'Exporting Site',
                subtitle:    'Your site backup is being created.',
                caution:     backgroundNote(res.status.options && res.status.options.export_destination),
                cautionTone: 'info',
                cancelable:  true,
                onCancel: function () {
                    cancelled = true;
                    sitessaverModal.disableCancel('Cancelling...');
                }
            });
            sitessaverModal.setSteps(steps.map(function (s) { return { id: s.id, label: s.label }; }));
            sitessaverModal.setActiveStep(currentStep);
            watchExportProgress({
                $form:       $form,
                $btn:        $btn,
                uid:         uid,
                gdriveJob:   res.gdrive_job_id,
                isCancelled: function () { return cancelled; },
                onDone:      function () {}
            });
        });

        bindDiscard($form, uid, 'Cancel this backup?', 'The backup stops and the partly written file is deleted.', 'Cancel backup', 'Backup cancelled.');
    }

    function bindDiscard($form, uid, title, message, confirmText, doneText) {
        $form.on('click', '.sitessaver-discard-btn', function () {
            sitessaverNotify.confirm({
                tone: 'danger',
                title: title,
                message: message,
                confirmText: confirmText,
                cancelText: 'Keep it',
                onConfirm: function () {
                    ajax('sitessaver_cancel_export', { uid: uid }, function () {
                        $('.sitessaver-resume-banner').remove();
                        $('#sitessaver-export-btn').prop('disabled', false);
                        sitessaverNotify.info(doneText);
                    }, function (err) {
                        sitessaverNotify.error(err.message || SS.strings.error);
                    });
                }
            });
        });
    }

    function checkActiveExport() {
        var $form = $('#sitessaver-export-form');
        if (!$form.length) return;

        ajax('sitessaver_get_export_status', {}, function (res) {
            if (!res || !res.status || res.status.status !== 'running') return;

            // Still moving (or just rescued): it needs no decision from the
            // user, only a way to watch it.
            if (Number(res.seconds_since_update) < 90 && !res.stalled) {
                showRunningBanner($form, res);
                return;
            }

            var steps       = res.steps;
            var uid         = res.status.uid;
            var currentStep = res.status.step_index;
            var stepLabel   = (steps[currentStep] && steps[currentStep].label) || 'in progress';
            var pct         = (steps[currentStep] && steps[currentStep].pct) || 0;

            // Show a banner above the form and let the user pick Resume or
            // Discard. An orphaned export is never resumed on page load.
            var banner =
                '<div class="sitessaver-resume-banner sitessaver-result-card" style="background:#fef7e0;border:1px solid #fde293;color:#9a6400;align-items:flex-start;">' +
                    '<i class="ri-time-line" style="font-size:24px;"></i>' +
                    '<div style="flex:1;">' +
                        '<strong style="display:block;margin-bottom:4px;">An export is already in progress</strong>' +
                        '<span>Step: ' + stepLabel + ' (' + pct + '%). Resume or discard it before starting a new export.</span>' +
                        '<div style="margin-top:12px;display:flex;gap:8px;">' +
                            '<button type="button" class="btn btn-primary sitessaver-resume-btn">Resume</button>' +
                            '<button type="button" class="btn btn-outline sitessaver-discard-btn" style="color:var(--sitessaver-danger);border-color:var(--sitessaver-danger);">Discard</button>' +
                        '</div>' +
                    '</div>' +
                '</div>';

            $form.prepend(banner);
            $('#sitessaver-export-btn').prop('disabled', true);

            $form.on('click', '.sitessaver-resume-btn', function () {
                $('.sitessaver-resume-banner').remove();
                runExportLoop($form, uid, steps, currentStep, res.gdrive_job_id);
            });

            bindDiscard($form, uid, 'Discard this export?', 'The partially written backup will be deleted and you will need to start a new export.', 'Discard export', 'Export discarded.');
        });
    }

    // ---------- TROUBLESHOOTING LOG (Help page) ----------

    $(document).on('click', '#sitessaver-log-clear', function () {
        var $btn = $(this);
        sitessaverNotify.confirm({
            title: 'Clear the troubleshooting log?',
            message: 'Older reference codes will no longer be found. Only do this once any open problem is sorted out.',
            confirmText: 'Clear log',
            cancelText: 'Keep it',
            onConfirm: function () {
                $btn.prop('disabled', true);
                ajax('sitessaver_log_clear', {}, function () {
                    window.location.reload();
                }, function (err) {
                    $btn.prop('disabled', false);
                    sitessaverNotify.error(normalizeError(err).message);
                });
            }
        });
    });

    checkActiveExport();

})(jQuery);
