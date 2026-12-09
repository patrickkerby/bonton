export default {
  init() {
    $.noConflict();

    $('.hamburger').click(function() {
      $(this).toggleClass('is-active');
      $('.navbar-collapse').toggleClass('is-active');
      $('body').toggleClass('is-active');
    });
    $('.menu-item').click(function(){
      $('body').removeClass('is-active');
      $('.navbar-collapse').removeClass('is-active');
      $('.hamburger').removeClass('is-active');
    });

  },
  finalize() {
    // JavaScript to be fired on all pages, after page specific JS is fired

    // Shop filters exist twice (mobile + desktop) with the same input ids, and
    // each form action keeps the category from the first page load. A later
    // tag click can submit the other form, which never had the subcategory
    // radio checked, so the original category in the action wins.
    function uniquifyWpfFormIds() {
      $('.wpf_form').each(function (index) {
        var $form = $(this);
        if ($form.attr('data-bonton-wpf-ids')) {
          return;
        }
        $form.attr('data-bonton-wpf-ids', '1');
        $form.find('[id]').each(function () {
          var id = this.id;
          if (!id || id.indexOf('bonton-wpf-') === 0) {
            return;
          }
          var next = 'bonton-wpf-' + index + '-' + id;
          $form.find('label[for="' + id + '"]').attr('for', next);
          this.id = next;
        });
      });
    }

    function syncWpfFormAction() {
      var url = new URL(window.location.href);
      // WPF builds the next address from this action and only adds fields
      // that are still checked. An unchecked tag is omitted, so leave those
      // params out of the action or they stay in the URL after you clear them.
      $('.wpf_form').first().find('input[type="checkbox"]').each(function () {
        var name = (this.name || '').replace(/\[\]$/, '');
        if (name) {
          url.searchParams.delete(name);
        }
      });
      $('.wpf_form').attr('action', url.pathname + url.search);
    }

    if ($('.wpf_form').length) {
      uniquifyWpfFormIds();
      syncWpfFormAction();

      // This Select2 build opens the list on mouse press and chooses the
      // option under the cursor on release. A normal click therefore lands
      // on All and closes. Only keep the release when the press started
      // on an option.
      var wpfSelectDownOnOption = false;
      document.addEventListener('mousedown', function (event) {
        var target = event.target;
        wpfSelectDownOnOption = !!(target && target.closest && target.closest('.wpf_selectbox .select2-results__option'));
      }, true);
      document.addEventListener('mouseup', function (event) {
        var target = event.target;
        var option = target && target.closest && target.closest('.wpf_selectbox .select2-results__option');
        if (option && !wpfSelectDownOnOption) {
          event.stopPropagation();
        }
        wpfSelectDownOnOption = false;
      }, true);
      $(document).on('wpf_ajax_success', function () {
        syncWpfFormAction();
        uniquifyWpfFormIds();
      });

      $(document).on('click', '.shop-browse-tag', function () {
        var slug = $(this).attr('data-tag');
        if (!slug) {
          return;
        }
        $('.wpf_form input[type="checkbox"][name="wpf_show-only[]"]').filter(function () {
          return this.value === slug;
        }).prop('checked', false);

        var $form = $();
        $('.wpf_form').each(function () {
          if ($(this).is(':visible')) {
            $form = $(this);
          }
        });
        if (!$form.length) {
          $form = $('.wpf_form').last();
        }
        $form.trigger('submit');
      });
    }

    $( '.pack' ).click(function() {
      $( this ).toggleClass( 'packed' );
    });

    // Stack cart/checkout bottom notices (loyalty points, errors, etc.) instead of overlapping.
    function stackBottomNotices() {
      var $body = $('body');

      if (!$body.hasClass('woocommerce-cart') && !$body.hasClass('woocommerce-checkout')) {
        return;
      }

      var $notices = $body.find('.woocommerce-error, .woocommerce-info, .woocommerce-message').not('.wc_points_redeem_earn_points').not('.wc_points_rewards_earn_points *');
      var $cartAlert = $body.find('.woocommerce-cart .alert:visible');
      var $items = $notices.add($cartAlert);

      if (!$items.length) {
        $body.css('padding-bottom', '');
        return;
      }

      var bottom = 0;

      $($items.get().reverse()).each(function() {
        var $el = $(this);

        $el.css({
          position: 'fixed',
          bottom: bottom + 'px',
          left: 0,
          width: '100%',
          margin: 0,
          zIndex: 1000000,
        });
        bottom += this.offsetHeight;
      });

      $body.css('padding-bottom', bottom + 'px');
    }

    stackBottomNotices();
    $(window).on('resize', stackBottomNotices);
    $(document.body).on('updated_checkout updated_cart_totals updated_wc_div', function() {
      window.requestAnimationFrame(stackBottomNotices);
    });

    // Mobile ingredients/storage popup: CSS "X" was non-interactive; inject a real close control.
    (function () {
      function ensureExtraInfoCollapseCloseButtons() {
        $('.extra-info .collapse').each(function () {
          var $collapse = $(this);

          if ($collapse.find('.collapse-panel-close').length) {
            return;
          }

          $collapse.prepend(
            '<button type="button" class="collapse-panel-close" aria-label="Close">' +
            '<span aria-hidden="true">&times;</span></button>'
          );
        });
      }

      function closeExtraInfoCollapse($collapse) {
        var collapseId = $collapse.attr('id');

        if (!collapseId) {
          return;
        }

        var $trigger = $('.extra-info a.showmore[href="#' + collapseId + '"]');

        $collapse.collapse('hide');
        $trigger.addClass('collapsed').attr('aria-expanded', 'false');
      }

      ensureExtraInfoCollapseCloseButtons();

      $(document).on('click', '.extra-info a.showmore', function () {
        ensureExtraInfoCollapseCloseButtons();
      });

      $(document).on('click', '.extra-info .collapse-panel-close', function (e) {
        e.preventDefault();
        e.stopPropagation();
        closeExtraInfoCollapse($(this).closest('.collapse'));
      });

      $(document).on('click', '.inside-thumb, .quick-view-button', function () {
        window.setTimeout(ensureExtraInfoCollapseCloseButtons, 200);
        window.setTimeout(ensureExtraInfoCollapseCloseButtons, 600);
      });

      $(document).on('shown.bs.collapse', '.extra-info .collapse', function () {
        ensureExtraInfoCollapseCloseButtons();
      });
    })();

    // Checkout: keep processing feedback in view when placing an order.
    $(document.body).on('checkout_place_order', function() {
      var $target = $('#place_order').length ? $('#place_order') : $('#order_review');
      if (!$target.length) {
        return;
      }
      var top = Math.max(0, $target.offset().top - (window.innerHeight * 0.4));
      $('html, body').animate({ scrollTop: top }, 250);
    });

    if ($('body').hasClass('woocommerce-order-received')) {
      var $order = $('.woocommerce-order').first();
      if ($order.length) {
        window.setTimeout(function() {
          $('html, body').animate({
            scrollTop: Math.max(0, $order.offset().top - 20),
          }, 300);
        }, 150);
      }
    }

    // --- Utility Banner: Global Date Picker ---
    // Uses bootstrap-datepicker (see main.js). On cart/checkout, WooCommerce loads
    // jQuery UI datepicker later and replaces `jQuery.fn.datepicker`, so we always
    // call the saved bootstrap plugin for #global-datepicker.
    (function() {
      var $btn = $('#global-date-picker-btn');
      var $dropdown = $('#global-date-dropdown');
      var $picker = $('#global-datepicker');
      var $utility = $('#site-header-utility');
      var mobileMax = 767;

      if (!$btn.length) return;

      function isMobileUtilityViewport() {
        return window.innerWidth <= mobileMax;
      }

      function utilityBannerDatepicker() {
        var p = window.bontonBootstrapDatepickerPlugin;
        if (p && p.DPGlobal) {
          return p;
        }
        return $.fn.datepicker;
      }

      var dayjs = require('dayjs');
      var leadHours = (window.bontonData && window.bontonData.needsExtraLeadTime == 1) ? 57 : 33;
      var startDate = dayjs().add(leadHours, 'hour').toDate();
      var isCartPage = $('body').hasClass('woocommerce-cart');
      var savePickupDateInFlight = false;
      var pickupDateWriteGeneration = 0;
      var previewedPickupYmd = null;
      var ignorePickerChange = true;
      var refreshInFlight = null;
      var refreshQueued = false;
      var headerUiInFlight = null;
      var suppressOutsideCloseUntil = 0;
      // Newest pick made while a save was in flight; sent once the current save returns
      // so saves reach the server in order (latest pick wins).
      var queuedPickupSave = null;
      // Last date the server confirmed; failed saves revert to this.
      var lastConfirmedPickup = null;
      // Header hydrate was deferred behind a resumed save; run it when the save chain settles.
      var hydrateAfterSave = false;
      var PICKUP_DATE_STORAGE_KEY = 'bonton_pickup_date';
      // Pick not yet confirmed by the server. Survives navigation so the next page
      // re-sends it instead of letting header hydration flash the old date back.
      var PENDING_SAVE_STORAGE_KEY = 'bonton_pickup_date_pending';
      var PENDING_SAVE_MAX_AGE_MS = 60000;

      function readCookie(name) {
        var match = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));
        if (!match) {
          return null;
        }
        try {
          return decodeURIComponent(match[1]);
        } catch (err) {
          return match[1];
        }
      }

      // bonton_lead_hours = "<lead hours>|<cart signature>", set server-side whenever
      // WooCommerce sets its cart cookies and cleared when the cart empties (filters.php).
      function readCartUiCookie() {
        var raw = readCookie('bonton_lead_hours');
        var parts = raw ? raw.split('|') : [];
        if (parts.length !== 2 || !parts[1]) {
          return null;
        }
        var hours = parseInt(parts[0], 10);
        return {
          hours: hours === 33 || hours === 57 ? hours : null,
          signature: parts[1],
        };
      }

      // Lead time (33 or 57) for the current cart from cookies, or null when unknown.
      function leadHoursFromCookies() {
        var hasItems = readCookie('woocommerce_items_in_cart') === '1';
        var ui = readCartUiCookie();
        if (!hasItems && !ui) {
          return 33; // Empty cart.
        }
        if (!hasItems || !ui) {
          // Cookies disagree (e.g. a session from before this cookie existed): ask the server.
          return null;
        }
        return ui.hours;
      }

      // Recomputed on each call so a long-open tab does not keep yesterday's start date.
      function setLeadHours(hours) {
        leadHours = hours;
        if (window.bontonData) {
          window.bontonData.needsExtraLeadTime = hours >= 57 ? 1 : 0;
        }
        startDate = dayjs().add(hours, 'hour').toDate();
      }

      // True when lead time is known locally (no server round trip needed).
      function syncLeadTimeFromCookies() {
        var hours = leadHoursFromCookies();
        if (hours === null) {
          return false;
        }
        setLeadHours(hours);
        return true;
      }

      // Small spinner on the closed date button while a pick is being saved.
      function setDateButtonSaving(on) {
        $btn.toggleClass('is-saving', on);
        $btn.attr('aria-busy', on ? 'true' : 'false');
        $btn.find('.utility-banner__date-caret')
          .toggleClass('fa-caret-down', !on)
          .toggleClass('fa-circle-notch fa-spin', on);
      }

      function readPendingPickupSave() {
        try {
          var parsed = JSON.parse(window.sessionStorage.getItem(PENDING_SAVE_STORAGE_KEY) || 'null');
          if (!parsed || !parsed.dateText || !parsed.ymd || !parsed.ts) {
            return null;
          }
          if (Date.now() - parsed.ts > PENDING_SAVE_MAX_AGE_MS) {
            window.sessionStorage.removeItem(PENDING_SAVE_STORAGE_KEY);
            return null;
          }
          return parsed;
        } catch (err) {
          return null;
        }
      }

      function writePendingPickupSave(pick) {
        try {
          if (!pick) {
            window.sessionStorage.removeItem(PENDING_SAVE_STORAGE_KEY);
            return;
          }
          window.sessionStorage.setItem(PENDING_SAVE_STORAGE_KEY, JSON.stringify({
            dateText: pick.dateText,
            ymd: pick.ymd,
            display: pick.display,
            ts: Date.now(),
          }));
        } catch (err) {
          // Ignore quota / private-mode failures.
        }
      }

      function formatPickupLabelFromDate(d) {
        var w = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
        var m = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        return w[d.getDay()] + ', ' + m[d.getMonth()] + ' ' + d.getDate();
      }

      function ymdFromDate(d) {
        if (!d || isNaN(d.getTime())) {
          return '';
        }
        return (
          d.getFullYear() +
          '-' +
          ('0' + (d.getMonth() + 1)).slice(-2) +
          '-' +
          ('0' + d.getDate()).slice(-2)
        );
      }

      function readStoredPickupDate() {
        try {
          var raw = window.sessionStorage.getItem(PICKUP_DATE_STORAGE_KEY);
          if (!raw) {
            return null;
          }
          var parsed = JSON.parse(raw);
          if (!parsed || typeof parsed !== 'object') {
            return null;
          }
          return parsed;
        } catch (err) {
          return null;
        }
      }

      function writeStoredPickupDate(ymd, display) {
        try {
          if (!ymd || !display) {
            window.sessionStorage.removeItem(PICKUP_DATE_STORAGE_KEY);
            return;
          }
          window.sessionStorage.setItem(
            PICKUP_DATE_STORAGE_KEY,
            JSON.stringify({ ymd: ymd, display: display })
          );
        } catch (err) {
          // Ignore quota / private-mode failures.
        }
      }

      var limitedMenuPeriodsCache = null;

      function readLimitedMenuPeriods() {
        if (limitedMenuPeriodsCache) {
          return limitedMenuPeriodsCache;
        }
        var el = document.getElementById('limited_menu_periods_global');
        if (!el || !el.textContent.trim()) {
          limitedMenuPeriodsCache = [];
          return limitedMenuPeriodsCache;
        }
        try {
          var parsed = JSON.parse(el.textContent.trim());
          limitedMenuPeriodsCache = Array.isArray(parsed) ? parsed : [];
        } catch (err) {
          limitedMenuPeriodsCache = [];
        }
        return limitedMenuPeriodsCache;
      }

      function limitedMenuPeriodForYmd(ymd) {
        if (!ymd) {
          return null;
        }
        var periods = readLimitedMenuPeriods();
        var i;
        for (i = 0; i < periods.length; i += 1) {
          if (periods[i].start && periods[i].end && ymd >= periods[i].start && ymd <= periods[i].end) {
            return periods[i];
          }
        }
        return null;
      }

      function applyLimitedMenuNotice(ymd) {
        var $notices = $('#limited-menu-notice, #cart-limited-menu-notice');
        if (!$notices.length) {
          return;
        }
        var period = limitedMenuPeriodForYmd(ymd);
        if (!period) {
          $notices.prop('hidden', true).attr('aria-hidden', 'true');
          return;
        }
        $notices.each(function () {
          var $el = $(this);
          $el.find('[data-limited-menu-text]').text(period.message || period.title || '');
          $el.find('[data-limited-menu-title]').text(period.title || '');
          var $link = $el.find('[data-limited-menu-link]');
          var $linkWrap = $el.find('[data-limited-menu-link-wrap]');
          if (period.url) {
            $link.attr('href', period.url).text(period.link_label || 'View limited menu');
            if ($linkWrap.length) {
              $linkWrap.prop('hidden', false);
            } else {
              $link.show();
            }
          } else if ($linkWrap.length) {
            $linkWrap.prop('hidden', true);
          } else {
            $link.hide();
          }
          $el.prop('hidden', false).attr('aria-hidden', 'false');
        });
      }

      function applyPickupDateLabel(ymd, display) {
        var $label = $btn.find('[data-pickup-date-label]');
        if (ymd && display) {
          var parts = String(ymd).split('-');
          if (parts.length === 3) {
            $picker.data('selected-date', parts[2] + '/' + parts[1] + '/' + parts[0]);
          }
          $label.text(display);
          writeStoredPickupDate(ymd, display);
        } else {
          $picker.data('selected-date', '');
          $label.text('Select pickup date');
          writeStoredPickupDate('', '');
        }
        $btn.attr('aria-busy', 'false');
        applyLimitedMenuNotice(previewedPickupYmd !== null ? previewedPickupYmd : (ymd || ''));
      }

      // Instant paint from this tab's last known date (never from HTML cache).
      (function paintPickupDateFromStorage() {
        var stored = readStoredPickupDate();
        if (stored && stored.ymd && stored.display) {
          applyPickupDateLabel(stored.ymd, stored.display);
        }
      })();

      function setUtilityBannerDateSaving(on, message) {
        var $overlay = $('#utility-banner-date-saving');
        if ($overlay.length) {
          $overlay.toggleClass('is-visible', on);
          $overlay.attr('aria-hidden', on ? 'false' : 'true');
          $overlay.find('span').text(message || 'Saving date…');
        }
        $dropdown.toggleClass('is-saving', on);
        // A pending date save keeps the button busy even after the overlay clears.
        $btn.attr('aria-busy', (on || $btn.hasClass('is-saving')) ? 'true' : 'false');
      }

      var deliveryToastTimer = null;

      function showUtilityDeliveryToast(message) {
        var text = Array.isArray(message) ? message.filter(Boolean).join('\n\n') : message;
        if (!text) {
          return;
        }

        var $host = $('.utility-banner__date');
        if (!$host.length) {
          return;
        }

        var $toast = $('#utility-banner-delivery-toast');
        if (!$toast.length) {
          $toast = $('<div id="utility-banner-delivery-toast" class="utility-banner__date-toast" role="status" aria-live="polite"></div>');
          $host.append($toast);
        }

        $toast.text(text).addClass('is-visible');

        if (deliveryToastTimer) {
          window.clearTimeout(deliveryToastTimer);
        }

        deliveryToastTimer = window.setTimeout(function () {
          $toast.removeClass('is-visible');
        }, 6000);
      }

      function revertPickupDate(prevStored) {
        previewedPickupYmd = prevStored && prevStored.ymd ? prevStored.ymd : '';
        if (prevStored && prevStored.ymd && prevStored.display) {
          applyPickupDateLabel(prevStored.ymd, prevStored.display);
          return;
        }
        applyPickupDateLabel('', '');
      }

      // POST save_pickup_date. keepalive lets the request finish if the shopper
      // navigates right after picking; jQuery fallback for browsers without fetch.
      function postPickupDate(dateText) {
        var ajaxUrl = window.bontonData.ajaxUrl;
        var fields = {
          action: 'save_pickup_date',
          nonce: window.bontonData.nonce,
          date: dateText,
        };

        if (!window.fetch || !window.URLSearchParams) {
          return $.ajax({
            url: ajaxUrl,
            type: 'POST',
            cache: false,
            data: fields,
            dataType: 'json',
            timeout: 30000,
          });
        }

        var body = new URLSearchParams();
        Object.keys(fields).forEach(function (key) {
          body.append(key, fields[key]);
        });
        var abort = window.AbortController ? new window.AbortController() : null;
        var timer = abort ? window.setTimeout(function () { abort.abort(); }, 30000) : null;

        return window.fetch(ajaxUrl, {
          method: 'POST',
          body: body,
          credentials: 'same-origin',
          cache: 'no-store',
          keepalive: true,
          signal: abort ? abort.signal : undefined,
        }).then(function (res) {
          if (timer) {
            window.clearTimeout(timer);
          }
          if (!res.ok) {
            throw new Error('save_pickup_date HTTP ' + res.status);
          }
          return res.json();
        }, function (err) {
          if (timer) {
            window.clearTimeout(timer);
          }
          throw err;
        });
      }

      function failPickupDateSave(resumed) {
        writePendingPickupSave(null);
        setDateButtonSaving(false);
        if (resumed || hydrateAfterSave) {
          hydrateAfterSave = false;
          // Previous page's pick: we don't know what was confirmed, so ask the server.
          refreshHeaderUiState();
        } else {
          revertPickupDate(lastConfirmedPickup);
        }
        showUtilityDeliveryToast('We couldn’t save your pickup date. Please try again.');
      }

      // Sends one pick. Only the newest pick's response updates the UI; an older
      // response just hands off to the queued pick.
      function sendPickupDateSave(pick, resumed) {
        savePickupDateInFlight = true;

        function handOffToQueued() {
          if (!queuedPickupSave) {
            return false;
          }
          var next = queuedPickupSave;
          queuedPickupSave = null;
          sendPickupDateSave(next, false);
          return true;
        }

        $.when(postPickupDate(pick.dateText)).then(function (response) {
          savePickupDateInFlight = false;
          if (handOffToQueued()) {
            return;
          }
          if (!response || !response.success) {
            failPickupDateSave(resumed);
            return;
          }

          var display = (response.data && response.data.date_display) || pick.display;
          // Bulk discount depends on the date (blackout dates switch it off).
          if (response.data && response.data.bulk_discount_progress) {
            applyUtilityBannerBulkProgress(response.data.bulk_discount_progress);
          }
          writePendingPickupSave(null);
          lastConfirmedPickup = { ymd: pick.ymd, display: display };
          applyPickupDateLabel(pick.ymd, display);

          if (isCartPage) {
            // Keep sidebar hidden field in sync so a stray form POST cannot restore an old date.
            var $dateInput = $('#dateInput');
            if ($dateInput.length) {
              $dateInput.val(pick.dateText);
            }
            // replace() avoids re-POSTing the cart calendar form (reload() replays the last POST).
            // Spinner stays on until the reload.
            setDateButtonSaving(true);
            window.location.replace(window.location.pathname + window.location.search);
            return;
          }

          setDateButtonSaving(false);

          if (hydrateAfterSave) {
            // Date is settled server-side now; hydrate count / bulk progress.
            hydrateAfterSave = false;
            hydrateHeader();
          }
          if (resumed) {
            return;
          }

          if (response.data) {
            var dateNotices = [];
            if (response.data.delivery_toast) {
              dateNotices.push(response.data.delivery_toast);
            }
            if (response.data.bulk_toast) {
              dateNotices.push(response.data.bulk_toast);
            }
            showUtilityDeliveryToast(dateNotices);
          }
        }, function () {
          savePickupDateInFlight = false;
          if (handOffToQueued()) {
            return;
          }
          failPickupDateSave(resumed);
        });
      }

      // Pick → label + close immediately, spinner on the button until the server confirms.
      function saveDateAndUpdate(dateText, pickedDate) {
        var pick = {
          dateText: dateText,
          ymd: ymdFromDate(pickedDate),
          display: formatPickupLabelFromDate(pickedDate),
        };

        if (!savePickupDateInFlight) {
          lastConfirmedPickup = readStoredPickupDate();
        }

        // Invalidates any in-flight header hydrate so it can't overwrite this pick.
        pickupDateWriteGeneration += 1;
        previewedPickupYmd = pick.ymd || '';
        applyPickupDateLabel(pick.ymd, pick.display);
        writePendingPickupSave(pick);
        hideUtilityDateDropdown();
        setDateButtonSaving(true);

        if (savePickupDateInFlight) {
          queuedPickupSave = pick;
          return;
        }

        sendPickupDateSave(pick, false);
      }

      // A pick from the previous page that wasn't confirmed before navigation. Re-send it
      // (idempotent) before hydrating, so the header never flashes back to the old date.
      // Returns true when a resume was started.
      function resumePendingPickupSave() {
        var pending = readPendingPickupSave();
        if (!pending) {
          return false;
        }
        pickupDateWriteGeneration += 1;
        previewedPickupYmd = pending.ymd;
        applyPickupDateLabel(pending.ymd, pending.display);
        setDateButtonSaving(true);
        hydrateAfterSave = true;
        sendPickupDateSave(pending, true);
        return true;
      }

      function parseVacationYmdToDates(ymdList) {
        return (ymdList || []).map(function (ymd) {
          var parts = String(ymd).split('-');
          if (parts.length !== 3) return null;
          var y = parseInt(parts[0], 10);
          var m = parseInt(parts[1], 10) - 1;
          var d = parseInt(parts[2], 10);
          if (isNaN(y) || isNaN(m) || isNaN(d)) return null;
          return new Date(y, m, d);
        }).filter(Boolean);
      }

      function destroyUtilityPicker() {
        if (!$picker.length) {
          return;
        }
        var dp = utilityBannerDatepicker();
        if ($picker.data('datepicker')) {
          dp.call($picker, 'destroy');
        }
        $picker.off('changeDate');
      }

      function initBootstrap() {
        if (!$picker.length) {
          return;
        }

        destroyUtilityPicker();

        var selectedDate = $picker.data('selected-date');
        var vacationRaw = document.getElementById('pickup_vacation_dates_global');
        var vacationYmd = [];
        if (vacationRaw && vacationRaw.textContent.trim()) {
          try {
            vacationYmd = JSON.parse(vacationRaw.textContent.trim());
            if (!Array.isArray(vacationYmd)) vacationYmd = [];
          } catch (err) {
            vacationYmd = [];
          }
        }
        var datesDisabled = parseVacationYmdToDates(vacationYmd);

        var dp = utilityBannerDatepicker();
        dp.call($picker, {
          format: 'dd/mm/yyyy',
          startDate: startDate,
          daysOfWeekDisabled: [0, 1],
          datesDisabled: datesDisabled,
          todayHighlight: true,
          maxViewMode: 0,
        });

        ignorePickerChange = true;
        $picker.on('changeDate', function (e) {
          if (ignorePickerChange) {
            return;
          }
          var d = e.date;
          var dd = ('0' + d.getDate()).slice(-2);
          var mm = ('0' + (d.getMonth() + 1)).slice(-2);
          var yyyy = d.getFullYear();
          saveDateAndUpdate(dd + '/' + mm + '/' + yyyy, d);
        });

        if (selectedDate) {
          var parts = selectedDate.split('/');
          if (parts.length === 3) {
            var d0 = new Date(parts[2], parts[1] - 1, parts[0]);
            dp.call($picker, 'setDate', d0);
          }
        }

        setTimeout(function () {
          ignorePickerChange = false;
        }, 100);
      }

      // Push current startDate / selected date into an existing picker without the
      // destroy + rebuild that initBootstrap() does (which flickered when the picker was open).
      function applyPickerOptions() {
        if (!$picker.length || !$picker.data('datepicker')) {
          return;
        }
        var dp = utilityBannerDatepicker();
        var wasIgnoring = ignorePickerChange;
        ignorePickerChange = true;
        dp.call($picker, 'setStartDate', startDate);
        var selectedDate = $picker.data('selected-date');
        var parts = selectedDate ? String(selectedDate).split('/') : [];
        if (parts.length === 3) {
          dp.call($picker, 'setDate', new Date(parts[2], parts[1] - 1, parts[0]));
        }
        ignorePickerChange = wasIgnoring;
      }

      function applyUtilityBannerBulkProgress(progress) {
        var $banner = $('.utility-banner');
        if (!$banner.length) {
          return;
        }

        // Blackout pickup date: say so, instead of implying the cart needs more bread.
        var unavailable = !!(progress && !progress.enabled && progress.unavailable_reason === 'blackout');
        $banner.toggleClass('is-bulk-unavailable', unavailable);

        if (!progress || !progress.enabled) {
          $banner.attr('data-total-units', '0');
          $banner.find('.utility-banner__dot').removeClass('filled tier-reached');
          $banner.find('.utility-banner__milestone').removeClass('reached');
          $banner.find('.utility-banner__bulk-label').text(
            unavailable ? 'Bulk discount not available this date' : 'Add bread for bulk savings'
          );
          return;
        }

        var totalUnits = progress.total_units || 0;
        var currentTier = progress.current_tier || 0;
        var unitsToNext = progress.units_to_next || 0;
        var label;

        $banner.attr('data-total-units', String(totalUnits));

        $banner.find('.utility-banner__dot').each(function (index) {
          var unitIndex = index + 1;
          var $dot = $(this);

          $dot.toggleClass('filled', totalUnits >= unitIndex);
          $dot.toggleClass(
            'tier-reached',
            unitIndex <= 5 ? currentTier >= 10 : currentTier >= 20
          );
        });

        $banner.find('.utility-banner__milestone').each(function (index) {
          $(this).toggleClass('reached', index === 0 ? currentTier >= 10 : currentTier >= 20);
        });

        if (currentTier >= 20) {
          label = '20% off bread!';
        } else if (currentTier >= 10) {
          label = '10% off! ' + Math.ceil(unitsToNext) + ' more for 20%';
        } else if (totalUnits > 0) {
          label = Math.ceil(unitsToNext) + ' more for 10% off bread';
        } else {
          label = 'Add bread for bulk savings';
        }

        $banner.find('.utility-banner__bulk-label').text(label);
      }

      function applyUtilityBannerFromState(data) {
        if (!data) {
          return;
        }

        applyUtilityBannerBulkProgress(data.bulk_discount_progress);

        if (typeof data.lead_time_hours !== 'undefined') {
          setLeadHours(parseInt(data.lead_time_hours, 10) || 33);
        }

        var ymd = data.session_pickup_date || data.date_ymd || '';
        var display = data.date_display || '';
        if (ymd && !display) {
          var sessionDate = dayjs(ymd, 'YYYY-MM-DD');
          if (sessionDate.isValid()) {
            display = sessionDate.format('ddd, MMM D');
          }
        }
        if (savePickupDateInFlight) {
          return;
        }

        applyPickupDateLabel(ymd, display);
        applyPickerOptions();
      }

      // Header state mirrored in the bonton_hdr cookie (filters.php), in the same shape the
      // bonton_header_ui_state endpoint returns. Null when the cookie is missing.
      function headerStateFromCookie() {
        var raw = readCookie('bonton_hdr');
        var p = raw ? raw.split('|') : [];
        if (p.length !== 9 || p[0] !== '2') {
          return null; // missing, or an older format: hydrate from the server instead
        }
        var ymd = p[1];
        var display = '';
        var ymdParts = ymd ? ymd.split('-') : [];
        if (ymdParts.length === 3) {
          var d = new Date(parseInt(ymdParts[0], 10), parseInt(ymdParts[1], 10) - 1, parseInt(ymdParts[2], 10));
          display = isNaN(d.getTime()) ? '' : formatPickupLabelFromDate(d);
        }
        return {
          date_ymd: display ? ymd : '',
          date_display: display,
          count: parseInt(p[2], 10) || 0,
          bulk_discount_progress: {
            enabled: p[3] === '1',
            total_units: parseFloat(p[4]) || 0,
            current_tier: parseInt(p[5], 10) || 0,
            units_to_next: parseFloat(p[6]) || 0,
            unavailable_reason: p[8] || '',
          },
        };
      }

      // Header from the cookie when present (no request); otherwise ask the server, whose
      // response also sets the cookie so later pages don't need to.
      function hydrateHeader() {
        var fromCookie = headerStateFromCookie();
        if (!fromCookie) {
          refreshHeaderUiState();
          return;
        }
        applyUtilityBannerFromState(fromCookie);
        $(document.body).trigger('bonton_header_ui_state_updated', [fromCookie]);
      }

      function fetchHeaderUiState() {
        if (!window.bontonData) {
          return $.Deferred().reject().promise();
        }

        return $.ajax({
          type: 'POST',
          url: window.bontonData.ajaxUrl,
          cache: false,
          data: {
            action: 'bonton_header_ui_state',
            nonce: window.bontonData.nonce,
          },
          dataType: 'json',
        });
      }

      function refreshHeaderUiState() {
        if (headerUiInFlight) {
          return headerUiInFlight;
        }

        var requestGeneration = pickupDateWriteGeneration;

        headerUiInFlight = fetchHeaderUiState()
          .done(function (response) {
            if (!response || !response.success || !response.data) {
              $btn.attr('aria-busy', 'false');
              return;
            }
            if (requestGeneration !== pickupDateWriteGeneration) {
              // A date was picked after this request started: its date is stale,
              // but cart count and bulk-discount progress are still current.
              applyUtilityBannerBulkProgress(response.data.bulk_discount_progress);
              $(document.body).trigger('bonton_header_ui_state_updated', [response.data]);
              return;
            }
            applyUtilityBannerFromState(response.data);
            $(document.body).trigger('bonton_header_ui_state_updated', [response.data]);
          })
          .fail(function () {
            $btn.attr('aria-busy', 'false');
          })
          .always(function () {
            headerUiInFlight = null;
          });

        return headerUiInFlight;
      }

      function fetchPickupCalendarState() {
        if (!window.bontonData) {
          return $.Deferred().reject().promise();
        }

        return $.ajax({
          type: 'POST',
          url: window.bontonData.ajaxUrl,
          cache: false,
          data: {
            action: 'bonton_cart_pickup_calendar_state',
            nonce: window.bontonData.nonce,
          },
          dataType: 'json',
        });
      }

      function refreshPickupCalendarState() {
        if (refreshInFlight) {
          // Cart changed again mid-request: re-fetch once this one lands so an
          // older response is never the last word.
          refreshQueued = true;
          return refreshInFlight;
        }

        refreshInFlight = fetchPickupCalendarState()
          .done(function (response) {
            if (!response || !response.success || !response.data) {
              $btn.attr('aria-busy', 'false');
              return;
            }
            applyUtilityBannerFromState(response.data);
            $(document.body).trigger('bonton_pickup_calendar_state_updated', [response.data]);
          })
          .fail(function () {
            $btn.attr('aria-busy', 'false');
            if (!$picker.data('datepicker')) {
              initBootstrap();
            }
          })
          .always(function () {
            refreshInFlight = null;
            if (refreshQueued) {
              refreshQueued = false;
              refreshPickupCalendarState();
            }
          });

        return refreshInFlight;
      }

      function measureDateDropdownWidth() {
        if ($dropdown.is(':visible')) {
          return $dropdown.outerWidth() || 0;
        }

        $dropdown.css({ display: 'block', visibility: 'hidden' });
        var width = $dropdown.outerWidth() || 0;
        $dropdown.css({ display: 'none', visibility: '' });

        return width;
      }

      function positionDateDropdown() {
        if (isMobileUtilityViewport() || !$utility.length) {
          $dropdown.css({ left: '', right: '', top: '', bottom: '', transform: '' });
          return;
        }

        var dropdownWidth = measureDateDropdownWidth() || 320;
        var utilityEl = $utility[0];
        var btnEl = $btn[0];
        var utilityRect = utilityEl.getBoundingClientRect();
        var btnRect = btnEl.getBoundingClientRect();
        var left = btnRect.left - utilityRect.left + (btnRect.width / 2) - (dropdownWidth / 2);
        var maxLeft = Math.max(0, utilityRect.width - dropdownWidth);

        left = Math.max(0, Math.min(left, maxLeft));

        $dropdown.css({
          left: left + 'px',
          right: 'auto',
          top: (btnRect.bottom - utilityRect.top + 8) + 'px',
          bottom: 'auto',
          transform: 'none',
        });
      }

      function showUtilityDateDropdown() {
        if (!$dropdown.is(':visible')) {
          positionDateDropdown();
          $dropdown.fadeIn(150, positionDateDropdown);
        } else {
          positionDateDropdown();
        }
        $('#bulk-info-popover').fadeOut(150);
      }

      function hideUtilityDateDropdown() {
        $dropdown.fadeOut(150);
        setUtilityBannerDateSaving(false);
      }

      function openUtilityDateDropdownWhenReady() {
        if ($dropdown.is(':visible')) {
          // Ignore toggles while the fallback "Loading calendar…" overlay is up.
          if ($dropdown.hasClass('is-saving')) {
            return;
          }
          hideUtilityDateDropdown();
          return;
        }

        // Lead time from cookies (empty cart, or bonton_lead_hours matching the cart hash):
        // open immediately with correct rules, no request.
        var leadKnown = syncLeadTimeFromCookies();

        if (!$picker.data('datepicker')) {
          initBootstrap();
        } else {
          applyPickerOptions();
        }
        showUtilityDateDropdown();

        if (leadKnown) {
          return;
        }

        // Fallback (cookie missing or for an older cart): block selection until the server
        // confirms lead time, so a long-fermentation cart can't pick a too-early date.
        // The response also sets the cookie, so the next open is instant.
        setUtilityBannerDateSaving(true, 'Loading calendar…');
        $.when(refreshInFlight || refreshPickupCalendarState()).always(function () {
          setUtilityBannerDateSaving(false);
          if ($dropdown.is(':visible')) {
            positionDateDropdown();
          }
        });
      }

      // Header state delivered by another response (background add-to-cart):
      // bulk dots / date label without a separate hydrate request.
      $(document.body).on('bonton_apply_header_state', function (_event, data) {
        applyUtilityBannerFromState(data);
      });

      // Cart changed. Off the cart page, the lead-time cookie arrives with the add/remove
      // response, so just re-read it (no extra request). The cart page's own calendar
      // (cart.js) still needs the full rules from the server.
      $(document.body).on(
        'updated_wc_div removed_from_cart wc_cart_emptied added_to_cart',
        function () {
          if (syncLeadTimeFromCookies()) {
            applyPickerOptions();
          }
          if (isCartPage) {
            refreshPickupCalendarState();
          }
        }
      );

      function bindUtilityDateOutsideClose() {
        $(document).on('mousedown touchstart', function(e) {
          if (Date.now() < suppressOutsideCloseUntil) {
            return;
          }

          if (
            !$dropdown.is(':visible') ||
            $dropdown.is(e.target) ||
            $dropdown.has(e.target).length > 0 ||
            $btn.is(e.target) ||
            $btn.has(e.target).length > 0
          ) {
            return;
          }

          $dropdown.fadeOut(150);
        });
      }

      if (isCartPage) {
        // Cart: scroll to the main cart calendar when it exists (avoid two inline pickers).
        // After the last item is removed, WooCommerce AJAX can replace markup and remove
        // #datepicker — fall back to the global dropdown used on other pages.
        $btn.on('click', function(e) {
          e.stopPropagation();
          suppressOutsideCloseUntil = Date.now() + 400;
          var $calendar = $('#datepicker');
          if ($calendar.length) {
            $('html, body').animate({ scrollTop: $calendar.offset().top - 80 }, 300);
            $calendar.closest('.calendar-container').css('outline', '2px solid #6fcf97');
            setTimeout(function() {
              $calendar.closest('.calendar-container').css('outline', '');
            }, 1500);
          } else {
            openUtilityDateDropdownWhenReady();
          }
        });

        bindUtilityDateOutsideClose();
      } else {
        $btn.on('click', function(e) {
          e.stopPropagation();
          suppressOutsideCloseUntil = Date.now() + 400;
          openUtilityDateDropdownWhenReady();
        });

        bindUtilityDateOutsideClose();
      }

      $(document.body).on('bonton_preview_pickup_date', function (e, ymd) {
        previewedPickupYmd = ymd || '';
        applyLimitedMenuNotice(previewedPickupYmd);
      });

      // Header on load (session date / bulk / cart count), from the bonton_hdr cookie when
      // present. Calendar lead time comes
      // from cookies when the picker opens; full rules are only fetched as a fallback.
      // An unconfirmed pick from the previous page is re-sent first (it hydrates after).
      if (!resumePendingPickupSave()) {
        hydrateHeader();
      }

      $(window).on('resize', positionDateDropdown);

      // bfcache (back/forward): re-hydrate so logo → home → product doesn't show a stale label.
      window.addEventListener('pageshow', function (event) {
        if (event.persisted) {
          var stored = readStoredPickupDate();
          if (stored && stored.ymd && stored.display) {
            applyPickupDateLabel(stored.ymd, stored.display);
          }
          if (savePickupDateInFlight || !resumePendingPickupSave()) {
            hydrateHeader();
          }
        }
      });
    })();

    // --- Utility Banner: Bulk Discount Popover ---
    (function() {
      var $btn = $('#bulk-info-btn');
      var $popover = $('#bulk-info-popover');
      var $utility = $('#site-header-utility');
      var mobileMax = 767;

      if (!$btn.length) return;

      function isDesktopViewport() {
        return window.innerWidth > mobileMax;
      }

      function measurePopoverWidth() {
        if ($popover.is(':visible')) {
          return $popover.outerWidth() || 0;
        }

        $popover.css({ display: 'block', visibility: 'hidden' });
        var width = $popover.outerWidth() || 0;
        $popover.css({ display: 'none', visibility: '' });

        return width;
      }

      function positionBulkPopover() {
        if (!isDesktopViewport() || !$utility.length) {
          $popover.css({ left: '', right: '', top: '', bottom: '' });
          return;
        }

        var popoverWidth = measurePopoverWidth() || 288;
        var utilityEl = $utility[0];
        var btnEl = $btn[0];
        var utilityRect = utilityEl.getBoundingClientRect();
        var btnRect = btnEl.getBoundingClientRect();
        var left = btnRect.left - utilityRect.left + (btnRect.width / 2) - (popoverWidth / 2);
        var maxLeft = Math.max(0, utilityRect.width - popoverWidth);

        left = Math.max(0, Math.min(left, maxLeft));

        $popover.css({
          left: left + 'px',
          right: 'auto',
          top: (btnRect.bottom - utilityRect.top + 8) + 'px',
          bottom: 'auto',
        });
      }

      $btn.on('click', function(e) {
        e.stopPropagation();
        if ($popover.is(':visible')) {
          $popover.fadeOut(150);
        } else {
          positionBulkPopover();
          $popover.fadeIn(150, positionBulkPopover);
        }
        $('#global-date-dropdown').fadeOut(150);
      });

      $(window).on('resize', positionBulkPopover);

      $(document).on('mousedown touchstart', function(e) {
        if (!$popover.is(e.target) && $popover.has(e.target).length === 0 && !$btn.is(e.target) && $btn.has(e.target).length === 0) {
          $popover.fadeOut(150);
        }
      });
    })();

    // --- Utility account dropdown (banner + mobile bar) ---
    (function () {
      var $accounts = $('.utility-account');
      if (!$accounts.length) {
        return;
      }

      function closeAllAccountPanels() {
        $accounts.each(function () {
          var $wrap = $(this);
          $wrap.find('.utility-account__trigger').attr('aria-expanded', 'false');
          $wrap.find('.utility-account__panel')
            .attr('aria-hidden', 'true')
            .prop('hidden', true);
        });
        $('body').removeClass('utility-account-open');
      }

      function openAccountPanel($wrap) {
        var $btn = $wrap.find('.utility-account__trigger');
        var $panel = $wrap.find('.utility-account__panel');
        $panel.prop('hidden', false);
        window.requestAnimationFrame(function () {
          $btn.attr('aria-expanded', 'true');
          $panel.attr('aria-hidden', 'false');
          $('body').addClass('utility-account-open');
        });
      }

      $accounts.each(function () {
        var $wrap = $(this);
        var $btn = $wrap.find('.utility-account__trigger');

        $btn.on('click', function (e) {
          e.stopPropagation();
          var isOpen = $btn.attr('aria-expanded') === 'true';
          closeAllAccountPanels();
          if (!isOpen) {
            openAccountPanel($wrap);
            $('#global-date-dropdown').fadeOut(150);
            $('#bulk-info-popover').fadeOut(150);
          }
        });
      });

      $(document).on('mousedown touchstart', function (e) {
        if (!$(e.target).closest('.utility-account').length) {
          closeAllAccountPanels();
        }
      });
    })();

    // --- Mobile: scroll-linked beige banner reveal (white util bar stays stuck) ---
    (function () {
      var $utility = $('#site-header-utility');
      var $banner = $('.utility-banner');
      if (!$utility.length || !$banner.length) {
        return;
      }

      var mobileMax = 767;
      var hideAmount = 0;
      var collapseAmount = 0;
      var bannerHeight = 0;
      var lastScrollY = window.pageYOffset || 0;
      var scrollTicking = false;
      var scrollEndTimer = null;
      var SCROLL_END_MS = 200;
      var ignoreScrollUntil = 0;

      function isMobileViewport() {
        return window.innerWidth <= mobileMax;
      }

      function resetBannerScrollState() {
        hideAmount = 0;
        collapseAmount = 0;
        $utility.css({
          '--header-shift': '0px',
          '--banner-collapse': '0px',
        });
        lastScrollY = window.pageYOffset || 0;
      }

      function measureFullBannerHeight() {
        var previousCollapse = collapseAmount;
        $utility.css('--banner-collapse', '0px');
        bannerHeight = $banner.outerHeight() || 0;
        $utility.css('--banner-collapse', previousCollapse + 'px');
      }

      function applyVisualShift() {
        if (!isMobileViewport()) {
          resetBannerScrollState();
          return;
        }

        var shift = Math.max(0, Math.min(bannerHeight, hideAmount));
        $utility.css('--header-shift', shift + 'px');
      }

      function settleBannerLayout() {
        clearTimeout(scrollEndTimer);

        if (!isMobileViewport()) {
          resetBannerScrollState();
          return;
        }

        var targetCollapse = Math.max(0, Math.min(bannerHeight, hideAmount));
        var layoutDelta = targetCollapse - collapseAmount;

        $utility.css('--header-shift', '0px');

        if (layoutDelta === 0) {
          lastScrollY = window.pageYOffset || 0;
          return;
        }

        $utility.css('--banner-collapse', targetCollapse + 'px');
        collapseAmount = targetCollapse;
        hideAmount = targetCollapse;

        // Collapsing shrinks the document — compensate once after scroll stops.
        // Expanding must not scrollTo: iOS treats it as downward scroll and re-hides the banner.
        if (layoutDelta > 0) {
          var scrollY = window.pageYOffset || 0;
          var targetScrollY = scrollY - layoutDelta;
          lastScrollY = targetScrollY;
          ignoreScrollUntil = Date.now() + 200;
          window.scrollTo(0, targetScrollY);
        } else {
          lastScrollY = window.pageYOffset || 0;
        }
      }

      function scheduleBannerLayoutSettlement() {
        clearTimeout(scrollEndTimer);
        scrollEndTimer = window.setTimeout(settleBannerLayout, SCROLL_END_MS);
      }

      function syncBannerOnScroll() {
        if (!isMobileViewport()) {
          resetBannerScrollState();
          scrollTicking = false;
          return;
        }

        if (Date.now() < ignoreScrollUntil) {
          lastScrollY = window.pageYOffset || 0;
          scrollTicking = false;
          return;
        }

        var scrollY = window.pageYOffset || 0;
        var delta = scrollY - lastScrollY;

        if (scrollY <= 0) {
          hideAmount = 0;
        } else if (delta > 0) {
          hideAmount = Math.min(bannerHeight, hideAmount + delta);
        } else if (delta < 0) {
          hideAmount = Math.max(0, hideAmount + delta);
        }

        lastScrollY = scrollY;

        if (delta < 0 || scrollY <= 0) {
          // Reveal: keep layout in sync while scrolling up so the banner stays visible after touch ends.
          clearTimeout(scrollEndTimer);
          settleBannerLayout();
        } else if (delta > 0) {
          // Hide: transform-only while scrolling down; settle after momentum stops.
          applyVisualShift();
          scheduleBannerLayoutSettlement();
        }

        scrollTicking = false;
      }

      measureFullBannerHeight();
      resetBannerScrollState();

      if (typeof ResizeObserver !== 'undefined') {
        var resizeObserver = new ResizeObserver(function () {
          var previousHeight = bannerHeight;
          measureFullBannerHeight();
          if (bannerHeight !== previousHeight) {
            hideAmount = Math.min(hideAmount, bannerHeight);
            collapseAmount = Math.min(collapseAmount, bannerHeight);
            applyVisualShift();
            settleBannerLayout();
          }
        });
        resizeObserver.observe($banner[0]);
      }

      $(window).on('scroll', function () {
        if (!scrollTicking) {
          window.requestAnimationFrame(syncBannerOnScroll);
          scrollTicking = true;
        }
      });

      if ('onscrollend' in window) {
        window.addEventListener('scrollend', settleBannerLayout, { passive: true });
      }

      $(window).on('resize', function () {
        measureFullBannerHeight();
        hideAmount = Math.min(hideAmount, bannerHeight);
        collapseAmount = Math.min(collapseAmount, bannerHeight);
        if (!isMobileViewport()) {
          resetBannerScrollState();
        } else {
          applyVisualShift();
          settleBannerLayout();
        }
      });
    })();

    // --- Mobile util bar: inline search field (override FiboSearch mobile layout) ---
    (function () {
      function initMobileUtilBarSearch() {
        var $wrap = $('.mobile-util-bar__search--field .dgwt-wcas-search-wrapp');
        if (!$wrap.length) {
          return;
        }

        $wrap.find(
          '.dgwt-wcas-search-icon, .js-dgwt-wcas-search-icon-handler, ' +
          '.dgwt-wcas-enable-mobile-form, .js-dgwt-wcas-enable-mobile-form, ' +
          '.dgwt-wcas-ico-magnifier-handler, .js-dgwt-wcas-ico-magnifier-handler'
        ).hide();

        var $form = $wrap.find('.dgwt-wcas-search-form');
        if ($form.length) {
          $form.css({
            display: 'flex',
            visibility: 'visible',
            opacity: 1,
            position: 'relative',
            left: 'auto',
            top: 'auto',
            minWidth: 0,
            width: '100%',
            maxWidth: '100%',
          }).show();
        }

        var $input = $wrap.find('.dgwt-wcas-search-input');
        if ($input.length) {
          $input.attr('placeholder', 'Search Products');
        }
      }

      initMobileUtilBarSearch();
      window.setTimeout(initMobileUtilBarSearch, 250);
      window.setTimeout(initMobileUtilBarSearch, 800);
    })();

    // --- Mobile shop search: scroll past sticky header/hero to product results ---
    (function () {
      var mobileMax = 767;
      var scrollFlagKey = 'bontonMobileShopSearchScroll';
      var didScroll = false;

      function isMobileViewport() {
        return window.innerWidth <= mobileMax;
      }

      function getSearchQuery() {
        var params = new URLSearchParams(window.location.search);
        var query = params.get('s');
        return query ? query.trim() : '';
      }

      function isShopResultsPage() {
        var body = document.body;
        return body.classList.contains('post-type-archive-product') ||
          body.classList.contains('woocommerce-shop') ||
          (body.classList.contains('search') && body.classList.contains('woocommerce'));
      }

      function shouldScrollToResults() {
        if (!isMobileViewport() || !isShopResultsPage()) {
          return false;
        }

        return getSearchQuery().length > 0 ||
          window.sessionStorage.getItem(scrollFlagKey) === '1';
      }

      function scrollToProductResults() {
        if (didScroll || !shouldScrollToResults()) {
          return;
        }

        var $products = $('ul.products').first();
        if (!$products.length) {
          return;
        }

        didScroll = true;
        window.sessionStorage.removeItem(scrollFlagKey);

        var offset = ($('#site-header-utility').outerHeight() || 0) + 8;
        var top = Math.max(0, $products.offset().top - offset);

        window.scrollTo(0, top);
      }

      $(document).on('submit', '.dgwt-wcas-search-form', function () {
        if (isMobileViewport()) {
          window.sessionStorage.setItem(scrollFlagKey, '1');
        }
      });

      $(function () {
        window.setTimeout(scrollToProductResults, 50);
        window.setTimeout(scrollToProductResults, 300);
      });

      $(window).on('load', scrollToProductResults);
    })();

    // Classic cart remove uses update_wc_div (not removed_from_cart fragments).
    // Do not rely on wc-cart-fragments on the cart page — full-page cache can serve
    // stale get_refreshed_fragments responses and overwrite the icon after remove.
    (function () {
      var cartCountRequest = null;
      var CART_COUNT_STORAGE_KEY = 'bonton_cart_count';

      function writeStoredCartCount(count) {
        try {
          window.sessionStorage.setItem(
            CART_COUNT_STORAGE_KEY,
            String(Math.max(0, parseInt(count, 10) || 0))
          );
        } catch (err) {
          // Ignore quota / private-mode failures.
        }
      }

      function readStoredCartCount() {
        try {
          var raw = window.sessionStorage.getItem(CART_COUNT_STORAGE_KEY);
          if (raw === null || raw === '') {
            return null;
          }
          var n = parseInt(raw, 10);
          return isNaN(n) ? null : n;
        } catch (err) {
          return null;
        }
      }

      function setCartIconCount(count) {
        var value = String(Math.max(0, parseInt(count, 10) || 0));
        $('#header-cart-count, #mobile-cart-count, .cart-icon__count').text(value);
        writeStoredCartCount(value);
      }

      var storedCount = readStoredCartCount();
      if (storedCount !== null) {
        setCartIconCount(storedCount);
      }

      // bonton_hdr cookie (filters.php) holds the server's latest count, kept current on
      // every cart change, so it wins over this tab's stored value. Read directly: the
      // banner module hydrates from it before this module's listeners are bound.
      function cartCountFromHeaderCookie() {
        var match = document.cookie.match(/(?:^|; )bonton_hdr=([^;]*)/);
        if (!match) {
          return null;
        }
        var parts;
        try {
          parts = decodeURIComponent(match[1]).split('|');
        } catch (err) {
          return null;
        }
        if (parts.length !== 9 || parts[0] !== '2') {
          return null;
        }
        var n = parseInt(parts[2], 10);
        return isNaN(n) ? null : n;
      }

      var cookieCount = cartCountFromHeaderCookie();
      if (cookieCount !== null) {
        setCartIconCount(cookieCount);
      }

      function readCartCountFromForm() {
        if (!$('.woocommerce-cart-form').length) {
          return null;
        }

        if ($('.wc-empty-cart-message').length) {
          return 0;
        }

        var count = 0;

        $('.woocommerce-cart-form').find('input[name^="cart["][name$="[qty]"]').each(function () {
          var qty = parseInt($(this).val(), 10);
          if (!isNaN(qty) && qty > 0) {
            count += qty;
          }
        });

        return count;
      }

      function fetchCartCountFromServer() {
        if (!window.bontonData || !window.bontonData.ajaxUrl) {
          return $.Deferred().reject().promise();
        }

        if (cartCountRequest) {
          cartCountRequest.abort();
        }

        cartCountRequest = $.post(window.bontonData.ajaxUrl, {
          action: 'bonton_cart_count',
          nonce: window.bontonData.nonce,
        });

        return cartCountRequest;
      }

      function syncCartIconCount() {
        var formCount = readCartCountFromForm();

        if (formCount !== null) {
          setCartIconCount(formCount);
        }

        fetchCartCountFromServer()
          .done(function (response) {
            if (response && response.success && response.data && typeof response.data.count !== 'undefined') {
              setCartIconCount(response.data.count);
            }
          })
          .always(function () {
            cartCountRequest = null;
          });
      }

      $(document.body).on('wc_cart_emptied', function () {
        setCartIconCount(0);
        syncCartIconCount();
      });

      $(document.body).on('updated_wc_div item_removed_from_classic_cart updated_cart_totals', function () {
        syncCartIconCount();
      });

      $(document.body).on('wc_fragments_refreshed', function () {
        var text = $('#header-cart-count, #mobile-cart-count, .cart-icon__count').first().text();
        var n = parseInt(text, 10);
        if (!isNaN(n)) {
          writeStoredCartCount(n);
        }
      });

      // Count from the fragments the add/remove response already carries
      // (add_to_cart_fragment() in filters.php). Only ask the server if they're missing.
      function countFromFragments(fragments) {
        if (!fragments) {
          return null;
        }
        var html = fragments['#header-cart-count'] || fragments['#mobile-cart-count'] || fragments['.cart-icon__count:not([id])'];
        if (!html) {
          return null;
        }
        var n = parseInt($('<div>').html(html).text(), 10);
        return isNaN(n) ? null : n;
      }

      $(document.body).on('bonton_cart_count_sync', function () {
        syncCartIconCount();
      });

      function headerStateFromFragments(fragments) {
        var html = fragments && fragments['div.bonton-header-state-fragment'];
        if (!html) {
          return null;
        }
        try {
          return JSON.parse($('<div>').html(html).children().first().attr('data-state') || 'null');
        } catch (err) {
          return null;
        }
      }

      $(document.body).on('added_to_cart removed_from_cart', function (_event, fragments) {
        if ($('body').hasClass('woocommerce-cart')) {
          return;
        }

        // Bulk-discount dots (+ date) from the same response, for every add path.
        var headerState = headerStateFromFragments(fragments);
        if (headerState) {
          $(document.body).trigger('bonton_apply_header_state', [headerState]);
        }

        var count = countFromFragments(fragments);
        if (count !== null) {
          setCartIconCount(count);
          return;
        }

        syncCartIconCount();
      });

      // Header UI hydrate includes cart count (avoids a second admin-ajax on load).
      $(document.body).on('bonton_header_ui_state_updated', function (_event, data) {
        if (data && typeof data.count !== 'undefined') {
          setCartIconCount(data.count);
        }
      });

      // Fallback if header hydrate is unavailable (e.g. wholesale / no utility banner)
      // and the header cookie hasn't been set yet.
      if (!$('#global-date-picker-btn').length && cookieCount === null) {
        syncCartIconCount();
      }

      window.addEventListener('pageshow', function (event) {
        if (event.persisted) {
          if ($('#global-date-picker-btn').length) {
            return;
          }
          var restoredCount = cartCountFromHeaderCookie();
          if (restoredCount !== null) {
            setCartIconCount(restoredCount);
            return;
          }
          syncCartIconCount();
        }
      });
    })();

    // --- Background add-to-cart (quick view + single product pages) ---
    // The product form is posted exactly as a normal submit would send it (so WooCommerce
    // and the add-ons / bundles / composites / min-max plugins validate as before), plus
    // bonton_ajax_add=1 so the server answers with JSON instead of re-rendering the page
    // (filters.php, wp_loaded:21). Anything unexpected falls back to a normal page load,
    // never a second submit.
    (function () {
      if (!window.fetch || !window.FormData) {
        return;
      }

      var toastTimer = null;

      function showCartToast(messages) {
        var html = (messages || []).filter(Boolean).join('<br>');
        if (!html) {
          html = 'Added to your cart.';
        }
        var $toast = $('#bonton-cart-toast');
        if (!$toast.length) {
          $toast = $('<div id="bonton-cart-toast" class="bonton-cart-toast" role="status" aria-live="polite"></div>');
          $('body').append($toast);
        }
        $toast.html(html).addClass('is-visible');
        if (toastTimer) {
          window.clearTimeout(toastTimer);
        }
        toastTimer = window.setTimeout(function () {
          $toast.removeClass('is-visible');
        }, 5000);
      }

      function clearFormErrors($form) {
        $form.siblings('.bonton-add-errors').remove();
      }

      function showFormErrors($form, errors) {
        clearFormErrors($form);
        var list = (errors || []).filter(Boolean);
        if (!list.length) {
          list = ['Sorry, we couldn’t add that to your cart. Please try again.'];
        }
        var $box = $('<ul class="woocommerce-error bonton-add-errors" role="alert"></ul>');
        list.forEach(function (msg) {
          $box.append($('<li></li>').html(msg));
        });
        $form.before($box);
        if ($box[0].scrollIntoView) {
          $box[0].scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        }
      }

      function closeQuickView($form) {
        if (!$form.closest('.pp_pic_holder').length) {
          return;
        }
        $('body').removeClass('quickview-open');
        if ($.prettyPhoto && $.prettyPhoto.close) {
          $.prettyPhoto.close();
        }
      }

      function setButtonLoading($button, on) {
        $button.toggleClass('loading', on).prop('disabled', on);
        if (on) {
          $button.attr('aria-busy', 'true');
        } else {
          $button.removeAttr('aria-busy');
        }
      }

      $(document).on('submit', '.quick-view form.cart', function (e) {
        // Another script (e.g. add-ons field validation) already stopped this submit.
        if (e.isDefaultPrevented()) {
          return;
        }

        var form = this;
        var $form = $(form);
        var submitter = e.originalEvent && e.originalEvent.submitter;
        var $button = submitter && $(submitter).is('.single_add_to_cart_button')
          ? $(submitter)
          : $form.find('.single_add_to_cart_button').first();

        if ($button.hasClass('loading')) {
          e.preventDefault(); // double click while the add is in flight
          return;
        }

        var data = new FormData(form);
        if (typeof data.has !== 'function') {
          return; // very old browser: normal submit
        }
        // FormData(form) omits the clicked button; simple products carry add-to-cart there.
        if (submitter && submitter.name && !data.has(submitter.name)) {
          data.append(submitter.name, submitter.value);
        } else if (!data.has('add-to-cart') && $button.attr('name') === 'add-to-cart') {
          data.append('add-to-cart', $button.val());
        }
        if (!data.has('add-to-cart')) {
          return; // unfamiliar form shape: let it submit normally
        }
        data.append('bonton_ajax_add', '1');

        e.preventDefault();
        clearFormErrors($form);
        setButtonLoading($button, true);

        window.fetch(form.action || window.location.href, {
          method: 'POST',
          body: data,
          credentials: 'same-origin',
          cache: 'no-store',
        })
          .then(function (res) {
            var type = res.headers.get('content-type') || '';
            if (res.redirected || type.indexOf('application/json') === -1) {
              // A plugin redirected, or the page rendered normally. The add has
              // already been processed, so load that page with a GET (no resubmit).
              window.location.assign(res.url || window.location.href);
              return null;
            }
            return res.json();
          })
          .then(function (resp) {
            if (!resp) {
              return;
            }
            setButtonLoading($button, false);

            if (!resp.success) {
              showFormErrors($form, resp.errors);
              return;
            }

            // Same event WooCommerce fires for its AJAX adds: updates the counter from the
            // fragments, refreshes the calendar's lead time, analytics listeners, etc.
            // Header state (bulk dots) arrives in the fragments; see the counter module.
            $(document.body).trigger('added_to_cart', [resp.fragments, resp.cart_hash, $button]);
            closeQuickView($form);
            showCartToast(resp.messages);
          })
          .catch(function () {
            setButtonLoading($button, false);
            // Unknown whether the add landed: show an error and re-check the real count.
            showFormErrors($form, ['We couldn’t confirm that was added. Please check your cart and try again.']);
            $(document.body).trigger('bonton_cart_count_sync');
          });
      });
    })();

    //Initialise popovers
    $(function () {
      $('[data-toggle="tooltip"]').tooltip();
    })

    //fake the radio buttons for product filter
    $( '.wpf_submenu label' ).click(function() {
      $('.checked').removeClass('checked');
      $( this ).addClass( 'checked' );
      $('.wpf_submenu input').prop('checked',false);

      // GA4: Track which product category filters are used
      if (window.gtag) {
        window.gtag('event', 'filter_category', {
          category_name: $(this).text().trim(),
        });
      }
    });

    // The following is to control the background overflow on body while a product modal is opened.
    // The close button that comes with the modal package is fucked, so we hide it via CSS, and make our own
    
    // add class to body when modal is triggered
    $(document).ready(function() {
      $(document).on('click', '.inside-thumb', function() {
        $('body').addClass('quickview-open');
      });

      // GA4: fire view_item when quick-view modal opens
      $(document).on('click', '.quick-view-button', function() {
        if (!window.gtag) return;
        var productId = $(this).data('product_id');
        var productName = $(this).attr('title') ||
                          $(this).find('h3').text().trim() ||
                          $(this).closest('.carousel-caption').find('h4').text().trim() ||
                          '';
        window.gtag('event', 'view_item', {
          items: [{
            item_id: String(productId),
            item_name: productName,
          }],
        });
      });
      // remove class from body when close button is clicked  
      $(document).on('click', '.close-product', function(e) {
        if (!$(e.target).is('.quickview'))
          $('.quickview-open').removeClass('quickview-open');
      });
      // remove class from body when you click on the overlay
      $(document).on('click', '.pp_overlay', function(e) {
        if (!$(e.target).is('.quickview-open'))
          $('.quickview-open').removeClass('quickview-open');
      });
      // remove class from body when you hit escape
      $(document).bind('keyup', function(e){ 
        if(e.which == 27){
          if (!$(e.target).is('.quickview-open'))
          $('.quickview-open').removeClass('quickview-open');
         }
      });
      // close the modal when you click on our new button  
      $('.close-product').on('click',function() { $.prettyPhoto.close(); });

      $('.modal').each(function () {
        const modalId = `#${$(this).attr('id')}`;
        if (window.location.href.indexOf(modalId) !== -1) {
            $(modalId).modal('show');
        }
      });

      // remove class from body when close button is clicked  
      $(document).on('click', '.close-product', function(e) {
        if (!$(e.target).is('.quickview')) {
          $('.quickview-open').removeClass('quickview-open'); }
      });

      // Enable slick lightbox on appropriate images
      $('main').slickLightbox({
        itemSelector: '.slick',
      });

      // ASSORTED ITEMS SELECTION BEHAVIOUR FOR MOBILE
      // Updated for Custom Product Addons Pro plugin (new structure)
      
      // Mobile trigger for assorted options - supports both old and new plugin structure
      $(document).on('click', '.assorted-section_parent label, .wcpa_field_wrap.assorted-section .wcpa_field_label', function() {
        // Support old structure
        $('.assorted-section_parent').addClass('show-assorted');
        // Support new structure
        $('.wcpa_field_wrap.assorted-section').addClass('show-assorted');
      });

      // Remove class when close button is clicked  
      $(document).on('click', '.assorted-selection-clear', function() {
        // Support old structure
        $('.assorted-section_parent').removeClass('show-assorted');
        // Support new structure
        $('.wcpa_field_wrap.assorted-section').removeClass('show-assorted');
      });

      // Add a fake submit button on the Assorted Items Selection textarea
      $(document).on('click', '.wcpa_has_options, .wcpa_wrap', function() {
        if ($('.assorted-selection-clear').length < 1) {
          // Try new structure first
          if ($('.wcpa_field_wrap.assorted-section').length > 0) {
            $('.wcpa_field_wrap.assorted-section textarea').after('<span class="assorted-selection-clear">Done!</span>');
          }
          // Fallback to old structure
          else if ($('.assorted-section').length > 0) {
            $('.assorted-section').after('<span class="assorted-selection-clear">Done!</span>');
          }
        }
      });

      $(document).on('click', '.woocommerce-variation-description p', function() {
        $('.woocommerce-variation-description').addClass('hide');
      });

      $('.input-group.date').datepicker({
        multidate: true,
        multidateSeparator:',',
      });

      // Custom controls for Quantity buttons
      function initQuantityButtons() {
        // Only add buttons to quantity inputs that don't already have them
        $('.quantity input').each(function() {
          const $input = $(this);
          const $quantityContainer = $input.closest('.quantity');
          
          console.log('Found quantity input:', $input.length, 'Existing buttons:', $quantityContainer.find('.quantity-button').length);
          
          // Check if buttons already exist
          if ($quantityContainer.find('.quantity-button').length === 0) {
            // Add the quantity buttons directly after the input
            $('<div class="quantity-button quantity-up">+</div><div class="quantity-button quantity-down">-</div>').insertAfter($input);
            console.log('Added quantity buttons to input');
          }
        });
      }

      // Set up auto-update cart functionality - MOVED INSIDE document.ready
      if ($('body').hasClass('woocommerce-cart')) {
        var triggerCartQtyUpdate = function($input) {
          var current = String($input.val());
          var committed = $input.data('qty-committed');

          if (committed === current) {
            return;
          }

          $input.data('qty-committed', current);
          $(document.body).data('bontonReloadCartAfterTotals', true);
          $('[name="update_cart"]').trigger('click');
        };

        $(document)
          .off('focus.autoUpdate', 'input.qty')
          .on('focus.autoUpdate', 'input.qty', function() {
            $(this).data('qty-committed', String($(this).val()));
          })
          .off('change.autoUpdate', 'input.qty')
          .on('change.autoUpdate', 'input.qty', function() {
            triggerCartQtyUpdate($(this));
          })
          .off('keydown.autoUpdate', 'input.qty')
          .on('keydown.autoUpdate', 'input.qty', function(e) {
            if (e.key === 'Enter' || e.keyCode === 13) {
              e.preventDefault();
              triggerCartQtyUpdate($(this));
              this.blur();
            }
          });

        $(document.body).on('updated_cart_totals.autoUpdate', function() {
          $('input.qty').each(function() {
            $(this).data('qty-committed', String($(this).val()));
          });
        });

        // Chrome mobile keeps qty inputs focused when the keyboard is dismissed.
        if (window.visualViewport) {
          var viewportHeight = window.visualViewport.height;

          window.visualViewport.addEventListener('resize', function() {
            var active = document.activeElement;
            var newHeight = window.visualViewport.height;

            if (active && active.matches('input.qty') && newHeight > viewportHeight + 40) {
              triggerCartQtyUpdate($(active));
            }

            viewportHeight = newHeight;
          });
        }
      }

      // Bind quantity button events
      $(document).off('click.quantityButtons').on('click.quantityButtons', '.quantity-up', function() {
        var $spinner = $(this).closest('.quantity');
        var $input = $spinner.find('input[type="number"]');
        var oldValue = parseFloat($input.val()) || 0;
        var max = parseFloat($input.attr('max')) || Infinity;
        var newVal = oldValue >= max ? oldValue : oldValue + 1;
        
        $input.val(newVal);
        
        // Only trigger change event on cart page for auto-update
        if ($('body').hasClass('woocommerce-cart')) {
          $input.trigger('change');
        }
      });

      $(document).off('click.quantityButtonsDown').on('click.quantityButtonsDown', '.quantity-down', function() {
        var $spinner = $(this).closest('.quantity');
        var $input = $spinner.find('input[type="number"]');
        var oldValue = parseFloat($input.val()) || 0;
        var min = parseFloat($input.attr('min')) || 0;
        var newVal = oldValue <= min ? oldValue : oldValue - 1;
        
        $input.val(newVal);
        
        // Only trigger change event on cart page for auto-update
        if ($('body').hasClass('woocommerce-cart')) {
          $input.trigger('change');
        }
      });

      // Initialize on page load
      initQuantityButtons();

      // Re-initialize after AJAX updates
      $(document.body).on('updated_cart_totals updated_checkout updated_wc_div', function() {
        initQuantityButtons();
      });

      // Initialize after quickview modal opens
      $(document).on('click', '.inside-thumb', function() {
        $('body').addClass('quickview-open');
        // Add multiple checks to ensure the modal content is loaded
        setTimeout(function() {
          initQuantityButtons();
        }, 200);
        
        // Also try after a longer delay in case content takes time to load
        setTimeout(function() {
          initQuantityButtons();
        }, 500);
      });

      // Listen for prettyPhoto events if available
      if (typeof $.prettyPhoto !== 'undefined') {
        $.prettyPhoto.open = (function(original) {
          return function() {
            var result = original.apply(this, arguments);
            // Multiple timeouts to catch different loading scenarios
            setTimeout(function() {
              initQuantityButtons();
            }, 100);
            setTimeout(function() {
              initQuantityButtons();
            }, 300);
            setTimeout(function() {
              initQuantityButtons();
            }, 600);
            return result;
          };
        })($.prettyPhoto.open);
      }

      // Also listen for any AJAX complete events that might indicate modal content loaded
      $(document).ajaxComplete(function() {
        if ($('body').hasClass('quickview-open')) {
          setTimeout(function() {
            initQuantityButtons();
          }, 50);
        }
      });

    });
  },
};