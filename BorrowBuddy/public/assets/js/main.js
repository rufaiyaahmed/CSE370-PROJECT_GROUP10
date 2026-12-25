/* =====================================================================
   BorrowBuddy - small helper scripts (plain JavaScript, no libraries)

   Every feature first checks whether its elements exist on the page, so
   this single file can be loaded everywhere. All forms also work without
   JavaScript: the server always validates everything again.
   ===================================================================== */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        setupMenuToggle();
        setupAlerts();
        setupConfirmations();
        setupImagePreviews();
        setupCopyButtons();
        setupBorrowForm();
        setupLiveSearch();
        setupAutoSubmit();
        setupDetailRows();
        setupDamageForm();
        setupPasswordToggle();
    });

    /* ---------- Dates (local time, YYYY-MM-DD) ---------- */
    function pad(number) {
        return number < 10 ? '0' + number : String(number);
    }

    function toDateString(date) {
        return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate());
    }

    function addDays(dateString, days) {
        var date = new Date(dateString + 'T00:00:00');
        date.setDate(date.getDate() + days);
        return toDateString(date);
    }

    function daysBetween(from, to) {
        var milliseconds = new Date(to + 'T00:00:00') - new Date(from + 'T00:00:00');
        return Math.round(milliseconds / 86400000);
    }

    /* ---------- Mobile menu (public navigation and admin sidebar) ---------- */
    function setupMenuToggle() {
        document.querySelectorAll('[data-nav-toggle]').forEach(function (button) {
            var menu = document.getElementById(button.getAttribute('aria-controls'));
            if (!menu) {
                return;
            }
            button.addEventListener('click', function () {
                var isOpen = menu.classList.toggle('open');
                button.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            });
        });

        // Clicking the dark backdrop closes the admin sidebar.
        document.querySelectorAll('[data-sidebar-close]').forEach(function (backdrop) {
            backdrop.addEventListener('click', function () {
                var sidebar = document.getElementById('admin-sidebar');
                if (sidebar) {
                    sidebar.classList.remove('open');
                }
            });
        });
    }

    /* ---------- Close buttons on success / error messages ---------- */
    function setupAlerts() {
        document.addEventListener('click', function (event) {
            var button = event.target.closest('.alert-close');
            if (button) {
                button.parentElement.remove();
            }
        });
    }

    /* ---------- Confirmation dialogs and notes ----------
       data-confirm="Are you sure?"           asks before the form is submitted
       data-prompt="Reason (optional)"        asks for a short note and puts it
       data-prompt-field="admin_note"         into the hidden field with that name */
    function setupConfirmations() {
        document.addEventListener('submit', function (event) {
            var form = event.target;
            var button = event.submitter || form.querySelector('[type="submit"]');
            var source = button && (button.dataset.confirm || button.dataset.prompt) ? button : form;

            if (source.dataset.prompt) {
                var answer = window.prompt(source.dataset.prompt, '');
                if (answer === null) {
                    event.preventDefault();
                    return;
                }
                var field = form.querySelector('[name="' + source.dataset.promptField + '"]');
                if (field) {
                    field.value = answer.trim();
                }
            } else if (source.dataset.confirm && !window.confirm(source.dataset.confirm)) {
                event.preventDefault();
            }
        });
    }

    /* ---------- Image preview + type/size check before uploading ---------- */
    function setupImagePreviews() {
        document.querySelectorAll('input[type="file"][data-preview]').forEach(function (input) {
            var preview = document.getElementById(input.dataset.preview);
            var errorBox = document.getElementById(input.id + '-error');
            var maxBytes = parseInt(input.dataset.maxBytes || '0', 10);

            input.addEventListener('change', function () {
                var file = input.files && input.files[0];
                if (errorBox) {
                    errorBox.textContent = '';
                }
                if (preview) {
                    preview.style.backgroundImage = '';
                    preview.classList.remove('has-image');
                }
                if (!file) {
                    return;
                }

                var problem = '';
                if (!/^image\/(jpeg|png|gif|webp)$/.test(file.type)) {
                    problem = 'Please choose a JPG, PNG, GIF or WEBP image.';
                } else if (maxBytes && file.size > maxBytes) {
                    problem = 'This image is too large. The maximum size is ' + (maxBytes / 1048576) + ' MB.';
                }
                if (problem) {
                    input.value = '';
                    if (errorBox) {
                        errorBox.textContent = problem;
                    } else {
                        window.alert(problem);
                    }
                    return;
                }

                if (preview) {
                    preview.style.backgroundImage = 'url("' + URL.createObjectURL(file) + '")';
                    preview.classList.add('has-image');
                }
            });
        });
    }

    /* ---------- "Copy" buttons for tracking references ---------- */
    function setupCopyButtons() {
        document.querySelectorAll('[data-copy]').forEach(function (button) {
            button.addEventListener('click', function () {
                var text = button.dataset.copy;
                var original = button.innerHTML;
                var showCopied = function () {
                    button.textContent = 'Copied!';
                    setTimeout(function () { button.innerHTML = original; }, 1800);
                };

                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(text).then(showCopied);
                } else {
                    // Fallback for older browsers
                    var area = document.createElement('textarea');
                    area.value = text;
                    document.body.appendChild(area);
                    area.select();
                    try {
                        document.execCommand('copy');
                        showCopied();
                    } catch (error) { /* copying is not supported */ }
                    area.remove();
                }
            });
        });
    }

    /* ---------- Borrow form: date limits and the selected item preview ---------- */
    function setupBorrowForm() {
        var form = document.getElementById('borrow-form');
        if (!form) {
            return;
        }

        var itemSelect = document.getElementById('item_id');
        var borrowDate = document.getElementById('borrow_date');
        var returnDate = document.getElementById('return_date');
        var note = document.getElementById('duration-note');
        var preview = document.getElementById('selected-item');

        function maxDaysForItem() {
            var option = itemSelect.options[itemSelect.selectedIndex];
            return option && option.dataset.maxDays ? parseInt(option.dataset.maxDays, 10) : 0;
        }

        function checkDates() {
            var maxDays = maxDaysForItem();
            var message = '';
            var isError = false;

            if (borrowDate.value && maxDays) {
                returnDate.min = addDays(borrowDate.value, 1);
                returnDate.max = addDays(borrowDate.value, maxDays);
            }

            if (!maxDays) {
                message = 'Choose an item to see how long you can borrow it.';
            } else if (borrowDate.value && returnDate.value) {
                var days = daysBetween(borrowDate.value, returnDate.value);
                if (days < 1) {
                    message = 'The return date must be after the borrowing date.';
                    isError = true;
                } else if (days > maxDays) {
                    message = 'This item can be borrowed for at most ' + maxDays + ' days.';
                    isError = true;
                } else {
                    message = 'You are requesting the item for ' + days + (days === 1 ? ' day.' : ' days.');
                }
            } else {
                message = 'This item can be borrowed for up to ' + maxDays + (maxDays === 1 ? ' day.' : ' days.');
            }

            if (note) {
                note.textContent = message;
                note.classList.toggle('field-error', isError);
                note.classList.toggle('duration-note', !isError);
            }
            return !isError;
        }

        function showSelectedItem() {
            if (!preview) {
                return;
            }
            var option = itemSelect.options[itemSelect.selectedIndex];
            if (!option || !option.value) {
                preview.hidden = true;
                return;
            }
            preview.hidden = false;
            preview.querySelector('[data-field="name"]').textContent = option.dataset.name;
            preview.querySelector('[data-field="meta"]').textContent =
                option.dataset.category + ' · ' + option.dataset.condition + ' · up to ' + option.dataset.maxDays + ' days';
            var thumb = preview.querySelector('.mini-thumb');
            thumb.className = 'mini-thumb thumb-' + option.dataset.slug;
            thumb.innerHTML = '';
            var image = document.createElement('img');
            image.alt = '';
            image.src = option.dataset.image || option.dataset.icon;
            if (option.dataset.image) {
                image.className = 'thumb-photo';
            }
            thumb.appendChild(image);
        }

        itemSelect.addEventListener('change', function () {
            showSelectedItem();
            checkDates();
        });
        borrowDate.addEventListener('change', checkDates);
        returnDate.addEventListener('change', checkDates);
        showSelectedItem();
        checkDates();

        form.addEventListener('submit', function (event) {
            if (!checkDates()) {
                event.preventDefault();
                returnDate.focus();
            }
        });
    }

    /* ---------- Browse page: live search with AJAX ---------- */
    function setupLiveSearch() {
        var form = document.getElementById('browse-filters');
        var results = document.getElementById('item-results');
        if (!form || !results || !window.fetch) {
            return;
        }
        var timer = null;

        function refresh() {
            var params = new URLSearchParams(new FormData(form));
            var query = params.toString();
            // Keep the address bar in step, so the results can be bookmarked.
            window.history.replaceState(null, '', form.action + (query ? '?' + query : ''));
            params.set('ajax', '1');
            results.classList.add('is-loading');

            fetch(form.action + '?' + params.toString())
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error('Request failed');
                    }
                    return response.text();
                })
                .then(function (html) {
                    results.innerHTML = html;
                })
                .catch(function () {
                    form.submit();   // fall back to a normal page load
                })
                .finally(function () {
                    results.classList.remove('is-loading');
                });
        }

        var searchInput = form.querySelector('[name="q"]');
        if (searchInput) {
            searchInput.addEventListener('input', function () {
                clearTimeout(timer);
                timer = setTimeout(refresh, 300);
            });
        }
        form.querySelectorAll('select').forEach(function (select) {
            select.addEventListener('change', refresh);
        });
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            refresh();
        });
    }

    /* ---------- Admin filters: submit as soon as a dropdown changes ---------- */
    function setupAutoSubmit() {
        document.querySelectorAll('select[data-autosubmit]').forEach(function (select) {
            select.addEventListener('change', function () {
                select.form.submit();
            });
        });
    }

    /* ---------- Admin tables: show / hide a details row ---------- */
    function setupDetailRows() {
        document.querySelectorAll('[data-toggle-row]').forEach(function (button) {
            var row = document.getElementById(button.dataset.toggleRow);
            if (!row) {
                return;
            }
            var label = button.querySelector('span');
            var closedText = label ? label.textContent : '';

            button.addEventListener('click', function () {
                row.hidden = !row.hidden;
                button.setAttribute('aria-expanded', row.hidden ? 'false' : 'true');
                if (label) {
                    label.textContent = row.hidden ? closedText : 'Hide';
                }
                if (!row.hidden) {
                    var firstField = row.querySelector('input:not([type="hidden"]), select, textarea');
                    if (firstField) {
                        firstField.focus();
                    }
                }
            });
        });
    }

    /* ---------- Damage report form: payment status follows the amount ---------- */
    function setupDamageForm() {
        var amount = document.getElementById('compensation_amount');
        var payment = document.getElementById('payment_status');
        if (!amount || !payment) {
            return;
        }
        var reportStatus = document.getElementById('report_status');
        var resolution = document.getElementById('final_resolution');

        function sync() {
            var value = parseFloat(amount.value || '0');
            var hasAmount = value > 0;

            Array.prototype.forEach.call(payment.options, function (option) {
                option.disabled = hasAmount ? option.value === 'Not Applicable' : option.value !== 'Not Applicable';
            });
            if (!hasAmount) {
                payment.value = 'Not Applicable';
            } else if (payment.value === 'Not Applicable') {
                payment.value = 'Unpaid';
            }

            if (reportStatus && resolution) {
                resolution.required = reportStatus.value === 'Resolved';
            }
        }

        amount.addEventListener('input', sync);
        if (reportStatus) {
            reportStatus.addEventListener('change', sync);
        }
        sync();
    }

    /* ---------- Login: show / hide the password ---------- */
    function setupPasswordToggle() {
        document.querySelectorAll('[data-password-toggle]').forEach(function (button) {
            var input = document.getElementById(button.dataset.passwordToggle);
            button.addEventListener('click', function () {
                var hidden = input.type === 'password';
                input.type = hidden ? 'text' : 'password';
                button.textContent = hidden ? 'Hide' : 'Show';
            });
        });
    }
})();
