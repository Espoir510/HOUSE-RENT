(function () {
    var menuToggle = document.querySelector('.mobile-menu-toggle');
    var mainNav = document.querySelector('.main-nav');
    if (menuToggle && mainNav) {
        menuToggle.addEventListener('click', function () {
            var open = mainNav.classList.toggle('open');
            menuToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }

    var toast = document.querySelector('.toast');
    var toastTimer;
    function showToast(message) {
        if (!toast) return;
        toast.textContent = message;
        toast.classList.add('show');
        window.clearTimeout(toastTimer);
        toastTimer = window.setTimeout(function () { toast.classList.remove('show'); }, 2600);
    }

    function bindOtherOption(selectSelector, fieldSelector, isRequired) {
        var requireValue = isRequired !== false;
        document.querySelectorAll(selectSelector).forEach(function (select) {
            var form = select.closest('form');
            var field = form && form.querySelector(fieldSelector);
            var input = field && field.querySelector('input');
            if (!field || !input) return;

            function update() {
                var isOther = select.value.toLowerCase() === 'other';
                field.hidden = !isOther;
                input.disabled = !isOther;
                input.required = isOther && requireValue;
            }

            select.addEventListener('change', update);
            update();
        });
    }

    bindOtherOption('[data-home-type-select]', '[data-home-type-other]', false);
    bindOtherOption('[data-property-type-select]', '[data-property-type-other]');
    bindOtherOption('[data-employment-status-select]', '[data-employment-status-other]');
    bindOtherOption('[data-income-source-select]', '[data-income-source-other]');
    bindOtherOption('[data-landlord-property-type-select]', '[data-landlord-property-type-other]');

    function initializePropertyMap(element) {
        if (!element || !window.L) return null;
        if (element.propertyMap) return element.propertyMap;

        var properties = JSON.parse(element.getAttribute('data-properties') || '[]');
        var map = window.L.map(element, { scrollWheelZoom: false }).setView([-1.2864, 36.8172], 12);
        var tiles = window.L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
        }).addTo(map);
        var coordinates = [];

        properties.forEach(function (property) {
            var latitude = Number(property.latitude);
            var longitude = Number(property.longitude);
            if (!Number.isFinite(latitude) || !Number.isFinite(longitude) || latitude < -90 || latitude > 90 || longitude < -180 || longitude > 180) return;

            var icon = window.L.divIcon({
                className: 'price-map-icon',
                html: '<span>' + property.currency + ' ' + Number(property.price).toLocaleString() + '</span>',
                iconAnchor: [30, 18]
            });
            var marker = window.L.marker([latitude, longitude], { icon: icon, title: property.title }).addTo(map);
            var popup = document.createElement('div');
            var link = document.createElement('a');
            link.href = '?page=property&id=' + encodeURIComponent(property.id);
            link.textContent = property.title;
            var rent = document.createElement('small');
            rent.textContent = property.currency + ' ' + Number(property.price).toLocaleString() + ' / month';
            popup.appendChild(link);
            popup.appendChild(document.createElement('br'));
            popup.appendChild(rent);
            marker.bindPopup(popup);
            coordinates.push([latitude, longitude]);
        });

        if (coordinates.length > 1) {
            map.fitBounds(coordinates, { padding: [35, 35], maxZoom: 15 });
        } else if (coordinates.length === 1) {
            map.setView(coordinates[0], 15);
        }

        var note = element.parentElement.querySelector('.map-note');
        if (note) {
            tiles.on('tileerror', function () {
                note.textContent = 'Map tiles are unavailable. Use the property address shown in each listing.';
            });
        }
        element.propertyMap = map;
        return map;
    }

    var listingMap = document.getElementById('listings-map');
    var detailMap = document.getElementById('property-detail-map');
    if (detailMap && !initializePropertyMap(detailMap)) {
        var detailMapNotice = detailMap.parentElement.querySelector('.map-note');
        if (detailMapNotice) detailMapNotice.textContent = 'Map unavailable. Use the property address shown here.';
    }

    document.addEventListener('click', function (event) {
        var locationButton = event.target.closest('[data-use-current-location]');
        if (locationButton) {
            var locationForm = locationButton.closest('form');
            var latitudeInput = locationForm && locationForm.querySelector('[name="latitude"]');
            var longitudeInput = locationForm && locationForm.querySelector('[name="longitude"]');
            if (!latitudeInput || !longitudeInput || !navigator.geolocation) {
                showToast('Location selection is unavailable in this browser.');
            } else {
                locationButton.disabled = true;
                navigator.geolocation.getCurrentPosition(function (position) {
                    latitudeInput.value = position.coords.latitude.toFixed(7);
                    longitudeInput.value = position.coords.longitude.toFixed(7);
                    locationButton.disabled = false;
                    showToast('Current location added to the map coordinates.');
                }, function () {
                    locationButton.disabled = false;
                    showToast('Could not access your location. Check browser permission and try again.');
                }, { enableHighAccuracy: true, timeout: 10000 });
            }
        }

        var addServiceButton = event.target.closest('[data-add-property-service]');
        if (addServiceButton) {
            var serviceEditor = addServiceButton.closest('[data-property-services]');
            var serviceList = serviceEditor && serviceEditor.querySelector('[data-service-list]');
            var sourceRow = serviceList && serviceList.querySelector('[data-service-row]');
            if (sourceRow) {
                var newRow = sourceRow.cloneNode(true);
                newRow.querySelectorAll('input').forEach(function (input) { input.value = ''; input.required = false; });
                newRow.querySelectorAll('select').forEach(function (select) { select.value = 'free'; });
                var feeField = newRow.querySelector('[data-service-fee]');
                if (feeField) feeField.hidden = true;
                serviceList.appendChild(newRow);
            }
        }

        var removeServiceButton = event.target.closest('[data-remove-property-service]');
        if (removeServiceButton) {
            var rowToRemove = removeServiceButton.closest('[data-service-row]');
            var serviceRows = rowToRemove && rowToRemove.parentElement;
            if (rowToRemove && serviceRows.children.length > 1) {
                rowToRemove.remove();
            } else if (rowToRemove) {
                rowToRemove.querySelectorAll('input').forEach(function (input) { input.value = ''; input.required = false; });
                rowToRemove.querySelectorAll('select').forEach(function (select) { select.value = 'free'; });
                var emptyFeeField = rowToRemove.querySelector('[data-service-fee]');
                if (emptyFeeField) emptyFeeField.hidden = true;
            }
        }

        var target = event.target.closest('[data-toast]');
        if (target) {
            event.preventDefault();
            showToast(target.getAttribute('data-toast'));
            var actionRow = target.closest('tr');
            if (target.classList.contains('mark-paid') && actionRow) {
                var paymentStatus = actionRow.querySelector('.status-pill');
                var gracePeriod = actionRow.querySelector('.grace-count');
                var reminderButton = actionRow.querySelector('.small-action');
                if (paymentStatus) {
                    paymentStatus.className = 'status-pill status-paid';
                    paymentStatus.textContent = 'Paid';
                }
                if (gracePeriod) gracePeriod.textContent = '—';
                if (reminderButton) reminderButton.remove();
            }
            if ((target.classList.contains('approve-button') || target.classList.contains('decline-button')) && actionRow) {
                var applicationStatus = actionRow.querySelector('.status-pill');
                if (applicationStatus) {
                    var approved = target.classList.contains('approve-button');
                    applicationStatus.className = 'status-pill ' + (approved ? 'status-active' : 'status-rejected');
                    applicationStatus.textContent = approved ? 'Approved' : 'Declined';
                }
            }
            var actionModal = target.closest('.modal-backdrop');
            if (actionModal) {
                actionModal.classList.remove('open');
                document.body.classList.remove('modal-open');
            }
        }

        var modalTrigger = event.target.closest('[data-modal-open]');
        if (modalTrigger) {
            var modal = document.getElementById(modalTrigger.getAttribute('data-modal-open'));
            if (modal) {
                modal.classList.add('open');
                document.body.classList.add('modal-open');
            }
        }

        if (event.target.classList.contains('modal-backdrop') || event.target.closest('.modal-close, .modal-close-action')) {
            var backdrop = event.target.closest('.modal-backdrop');
            if (backdrop) backdrop.classList.remove('open');
            document.body.classList.remove('modal-open');
        }

        var save = event.target.closest('.save-button');
        if (save) {
            event.preventDefault();
            save.classList.toggle('is-saved');
            showToast(save.classList.contains('is-saved') ? 'Saved to your shortlist' : 'Removed from your shortlist');
        }

        var filter = event.target.closest('.filter-tab');
        if (filter) {
            document.querySelectorAll('.filter-tab').forEach(function (item) { item.classList.remove('active'); });
            filter.classList.add('active');
            var role = filter.getAttribute('data-filter');
            document.querySelectorAll('.user-rows tr').forEach(function (row) {
                row.hidden = role !== 'all' && row.getAttribute('data-role') !== role;
            });

        }

        var view = event.target.closest('.view-button');
        if (view) {
            document.querySelectorAll('.view-button').forEach(function (item) { item.classList.remove('active'); });
            view.classList.add('active');
            var layout = document.querySelector('.listing-layout');
            if (layout) {
                layout.classList.remove('grid-only', 'split-view', 'map-only');
                layout.classList.add(view.getAttribute('data-view') === 'list' ? 'grid-only' : view.getAttribute('data-view') === 'map' ? 'map-only' : 'split-view');
                if (view.getAttribute('data-view') !== 'list' && listingMap) {
                    window.setTimeout(function () {
                        var map = initializePropertyMap(listingMap);
                        if (map) map.invalidateSize();
                    }, 0);
                }
            }
        }

        var next = event.target.closest('.next-step');
        if (next) {
            var current = next.closest('.form-step');
            var required = current.querySelectorAll('[required]');
            var valid = true;
            required.forEach(function (field) {
                if (!field.checkValidity()) {
                    field.reportValidity();
                    valid = false;
                }
            });
            if (!valid) return;
            moveStep(current, 1);
        }
        var previous = event.target.closest('.prev-step');
        if (previous) moveStep(previous.closest('.form-step'), -1);
    });

    document.addEventListener('change', function (event) {
        if (event.target.matches('input[type="file"]')) {
            updateFileSelection(event.target);
        }
        if (event.target.matches('[name="currency_code"]')) {
            var propertyForm = event.target.closest('form');
            if (propertyForm) {
                propertyForm.querySelectorAll('[data-service-currency]').forEach(function (label) {
                    label.textContent = event.target.value;
                });
            }
        }
        if (event.target.matches('[data-service-price-type]')) {
            var serviceRow = event.target.closest('[data-service-row]');
            var feeField = serviceRow && serviceRow.querySelector('[data-service-fee]');
            var feeInput = feeField && feeField.querySelector('input');
            if (feeField) feeField.hidden = event.target.value !== 'paid';
            if (feeInput) feeInput.required = event.target.value === 'paid';
        }
    });

    function moveStep(current, direction) {
        var steps = Array.prototype.slice.call(document.querySelectorAll('.form-step'));
        var index = steps.indexOf(current);
        var nextIndex = index + direction;
        if (nextIndex < 0 || nextIndex >= steps.length) return;
        steps[index].classList.remove('active');
        steps[nextIndex].classList.add('active');
        document.querySelectorAll('.stepper .step').forEach(function (step, stepIndex) {
            step.classList.toggle('active', stepIndex === nextIndex);
            step.classList.toggle('done', stepIndex < nextIndex);
        });
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    document.querySelectorAll('[data-table-search]').forEach(function (input) {
        input.addEventListener('input', function () {
            var query = input.value.toLowerCase().trim();
            var table = input.closest('.table-panel');
            if (!table) return;
            table.querySelectorAll('tbody tr').forEach(function (row) {
                row.hidden = query !== '' && !row.textContent.toLowerCase().includes(query);
            });
        });
    });

    function updateNotificationTarget(form) {
        var scope = form.querySelector('[data-notification-scope]');
        var roleField = form.querySelector('[data-notification-role-field]');
        var usersField = form.querySelector('[data-notification-users-field]');
        var roleSelect = roleField && roleField.querySelector('select');
        var usersSelect = usersField && usersField.querySelector('select');
        var isRoleTarget = scope && scope.value === 'role';
        var isUserTarget = scope && scope.value === 'selected';
        if (roleField) roleField.hidden = !isRoleTarget;
        if (roleSelect) roleSelect.disabled = !isRoleTarget;
        if (usersField) usersField.hidden = !isUserTarget;
        if (usersSelect) usersSelect.disabled = !isUserTarget;
    }

    function updateFileSelection(input) {
        var uploadBox = input.closest('.upload-box');
        var anchor = uploadBox || input;
        var status = anchor.nextElementSibling;
        if (status && !status.hasAttribute('data-file-selection-status')) status = null;
        if (!status) {
            status = document.createElement('small');
            status.className = 'file-selection-status';
            status.setAttribute('data-file-selection-status', '');
            status.setAttribute('aria-live', 'polite');
            anchor.insertAdjacentElement('afterend', status);
        }
        var files = input.files ? Array.prototype.slice.call(input.files) : [];
        status.textContent = files.length
            ? 'Ready to upload: ' + files.map(function (file) { return file.name; }).join(', ') + '. Submit this form to save.'
            : 'No file selected yet.';
        status.classList.toggle('is-ready', files.length > 0);
    }

    document.querySelectorAll('input[type="file"]').forEach(updateFileSelection);

    document.querySelectorAll('[data-notification-form]').forEach(function (form) {
        updateNotificationTarget(form);
        var scope = form.querySelector('[data-notification-scope]');
        if (scope) {
            scope.addEventListener('change', function () { updateNotificationTarget(form); });
        }
    });

    var switchButton = document.querySelector('.switch[role="switch"]');
    if (switchButton) {
        switchButton.addEventListener('click', function () {
            var enabled = switchButton.getAttribute('aria-checked') === 'true';
            switchButton.setAttribute('aria-checked', enabled ? 'false' : 'true');
            showToast(enabled ? 'Automatic listing hide is paused' : 'Automatic listing hide is on');
        });
    }

    document.querySelectorAll('.contact-form').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (form.classList.contains('server-form')) return;
            event.preventDefault();
            if (!form.reportValidity()) return;
            showToast('Thanks — your message has been received');
            form.reset();
            var modal = form.closest('.modal-backdrop');
            if (modal) modal.classList.remove('open');
        });
    });

    var applicationForm = document.querySelector('[data-multi-step]');
    if (applicationForm) {
        applicationForm.addEventListener('submit', function (event) {
            if (applicationForm.classList.contains('server-form')) return;
            event.preventDefault();
            if (!applicationForm.reportValidity()) return;
            showToast('Application submitted — we’ll be in touch soon');
            applicationForm.reset();
            document.querySelectorAll('.form-step').forEach(function (step, index) { step.classList.toggle('active', index === 0); });
            document.querySelectorAll('.stepper .step').forEach(function (step, index) { step.classList.toggle('active', index === 0); step.classList.remove('done'); });
        });
    }

    document.querySelectorAll('.ticket-footer select').forEach(function (select) {
        select.addEventListener('change', function () {
            if (select.value !== 'Update status') {
                showToast('Ticket status updated to ' + select.value);
                var status = select.closest('.ticket-footer').querySelector('.status-pill');
                if (status) {
                    var value = select.value.toLowerCase();
                    status.className = 'status-pill ' + (value === 'resolved' ? 'status-active' : value === 'in progress' ? 'status-due' : 'status-pending');
                    status.textContent = select.value;
                }
            }
            select.selectedIndex = 0;
        });
    });

})();
