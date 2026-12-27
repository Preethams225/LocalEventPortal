/**
 * LocalEvent Portal - Main Interactive Scripts
 */

document.addEventListener('DOMContentLoaded', function () {
    // 0. Automatic CSRF Token Attachment for POST Forms & Same-Origin Fetch Calls
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    const csrfToken = csrfMeta ? csrfMeta.getAttribute('content') : '';
    if (csrfToken) {
        function ensureFormCsrf(form) {
            if (!form || (form.method || '').toUpperCase() !== 'POST') return;
            let input = form.querySelector('input[name="csrf_token"]');
            if (!input) {
                input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'csrf_token';
                form.appendChild(input);
            }
            input.value = csrfToken;
        }
        document.querySelectorAll('form[method="POST"], form[method="post"]').forEach(ensureFormCsrf);
        document.addEventListener('submit', function (e) {
            ensureFormCsrf(e.target);
        }, true);

        const origFetch = window.fetch;
        window.fetch = function (resource, options) {
            const opts = options ? Object.assign({}, options) : {};
            const urlStr = typeof resource === 'string' ? resource : (resource && resource.url ? resource.url : '');
            const method = (opts.method || 'GET').toUpperCase();
            if (method === 'POST' && urlStr && !/^https?:\/\//i.test(urlStr)) {
                opts.headers = Object.assign({}, opts.headers || {}, { 'X-CSRF-Token': csrfToken });
            }
            return origFetch.call(this, resource, opts);
        };
    }

    // 1. Flash alert auto-dismissal
    const alerts = document.querySelectorAll('.alert');
    alerts.forEach(function (alert) {
        setTimeout(function () {
            alert.style.opacity = '0';
            alert.style.transform = 'translateY(-10px)';
            setTimeout(function () { alert.remove(); }, 300);
        }, 4000);
    });

    // 2. Modal open/close handlers
    window.openModal = function (modalId) {
        const modal = document.getElementById(modalId);
        if (modal) {
            modal.classList.add('active');
            document.body.style.overflow = 'hidden';
        }
    };

    window.closeModal = function (modalId) {
        const modal = document.getElementById(modalId);
        if (modal) {
            modal.classList.remove('active');
            document.body.style.overflow = '';
        }
    };

    // Close modal on backdrop click
    document.querySelectorAll('.modal-overlay').forEach(function (overlay) {
        overlay.addEventListener('click', function (e) {
            if (e.target === overlay) {
                overlay.classList.remove('active');
                document.body.style.overflow = '';
            }
        });
    });

    // 3. Tab switching (e.g., in Dashboard, Club Profile, or Auth Modal)
    window.activateTab = function (targetId) {
        if (!targetId) return;
        const targetBtn = document.querySelector('[data-tab-target="' + targetId + '"]');
        const targetPanel = document.getElementById(targetId);

        if (targetBtn) {
            const parent = targetBtn.closest('.tabs-container') || document;
            targetBtn.parentElement.querySelectorAll('[data-tab-target]').forEach(function (b) {
                b.classList.remove('active');
            });
            targetBtn.classList.add('active');

            parent.querySelectorAll('.tab-content').forEach(function (panel) {
                panel.classList.remove('active');
            });

            if (targetPanel) {
                targetPanel.classList.add('active');
            }
        } else if (targetPanel) {
            const parent = targetPanel.closest('.tabs-container') || document;
            parent.querySelectorAll('.tab-content').forEach(function (panel) {
                panel.classList.remove('active');
            });
            targetPanel.classList.add('active');
        }
    };

    const tabButtons = document.querySelectorAll('[data-tab-target]');
    tabButtons.forEach(function (btn) {
        btn.addEventListener('click', function () {
            const targetId = btn.getAttribute('data-tab-target');
            window.activateTab(targetId);
            if (history.pushState) {
                history.pushState(null, null, '#' + targetId);
            } else {
                window.location.hash = targetId;
            }
        });
    });

    // Auto-switch tab based on URL hash
    function checkHashTab() {
        if (window.location.hash) {
            const hashId = window.location.hash.replace('#', '');
            window.activateTab(hashId);
        }
    }
    checkHashTab();
    window.addEventListener('hashchange', checkHashTab);

    // 4. Live Event Search, Timeline, Sort & Club Filter
    const searchInput = document.getElementById('eventSearchInput');
    const categoryPills = document.querySelectorAll('.filter-pill[data-category]');
    const priceFilter = document.getElementById('priceFilterSelect');
    const timeFilter = document.getElementById('timeFilterSelect');
    const sortFilter = document.getElementById('sortFilterSelect');
    const eventsGrid = document.getElementById('eventsGridContainer');
    const eventCards = Array.from(document.querySelectorAll('.event-card-item'));
    const countLabel = document.getElementById('eventsCountLabel');

    let currentCategory = 'all';

    function filterEvents() {
        if (!eventCards.length) return;

        const query = searchInput ? searchInput.value.toLowerCase().trim() : '';
        const priceVal = priceFilter ? priceFilter.value : 'all';
        const timeVal = timeFilter ? timeFilter.value : 'all';
        const sortVal = sortFilter ? sortFilter.value : 'date_asc';
        const todayStr = new Date().toISOString().slice(0, 10);

        if (eventsGrid && sortVal) {
            const sorted = eventCards.slice().sort(function (a, b) {
                if (sortVal === 'fee_asc') {
                    return parseFloat(a.getAttribute('data-fee') || '0') - parseFloat(b.getAttribute('data-fee') || '0');
                }
                if (sortVal === 'popular') {
                    return parseInt(b.getAttribute('data-attendees') || '0', 10) - parseInt(a.getAttribute('data-attendees') || '0', 10);
                }
                return (a.getAttribute('data-date') || '').localeCompare(b.getAttribute('data-date') || '');
            });
            sorted.forEach(function (card) { eventsGrid.appendChild(card); });
        }

        let visibleCount = 0;

        eventCards.forEach(function (card) {
            const title = card.getAttribute('data-title')?.toLowerCase() || '';
            const venue = card.getAttribute('data-venue')?.toLowerCase() || '';
            const club = card.getAttribute('data-club')?.toLowerCase() || '';
            const cat = card.getAttribute('data-category')?.toLowerCase() || '';
            const fee = parseFloat(card.getAttribute('data-fee') || '0');
            const evDate = card.getAttribute('data-date') || '';

            const matchesCat = (currentCategory === 'all' || cat === currentCategory.toLowerCase());
            const matchesQuery = !query || title.includes(query) || venue.includes(query) || club.includes(query);

            let matchesPrice = true;
            if (priceVal === 'free') {
                matchesPrice = (fee === 0);
            } else if (priceVal === 'paid') {
                matchesPrice = (fee > 0);
            }

            let matchesTime = true;
            if (timeVal === 'upcoming') {
                matchesTime = (!evDate || evDate >= todayStr);
            } else if (timeVal === 'past') {
                matchesTime = (evDate !== '' && evDate < todayStr);
            }

            if (matchesCat && matchesQuery && matchesPrice && matchesTime) {
                card.style.display = '';
                visibleCount++;
            } else {
                card.style.display = 'none';
            }
        });

        if (countLabel) {
            countLabel.innerText = 'Showing ' + visibleCount + ' event(s)';
        }

        const noResultsEl = document.getElementById('noEventsNotice');
        if (noResultsEl) {
            noResultsEl.style.display = visibleCount === 0 ? 'block' : 'none';
        }
    }

    if (searchInput) searchInput.addEventListener('input', filterEvents);
    if (priceFilter) priceFilter.addEventListener('change', filterEvents);
    if (timeFilter) timeFilter.addEventListener('change', filterEvents);
    if (sortFilter) sortFilter.addEventListener('change', filterEvents);

    // Live Club Search
    const clubSearchInput = document.getElementById('clubSearchInput');
    const clubCards = document.querySelectorAll('.club-card-item');
    if (clubSearchInput && clubCards.length) {
        clubSearchInput.addEventListener('input', function () {
            const q = clubSearchInput.value.toLowerCase().trim();
            clubCards.forEach(function (card) {
                const name = (card.getAttribute('data-name') || '').toLowerCase();
                const cat = (card.getAttribute('data-category') || '').toLowerCase();
                card.style.display = (!q || name.includes(q) || cat.includes(q)) ? '' : 'none';
            });
        });
    }

    categoryPills.forEach(function (pill) {
        pill.addEventListener('click', function (e) {
            e.preventDefault();
            categoryPills.forEach(p => p.classList.remove('active'));
            pill.classList.add('active');
            currentCategory = pill.getAttribute('data-category');
            filterEvents();
        });
    });

    // 5. Real-Time Razorpay Payment Modal & Organizer QR Display
    window.openPaymentModal = function (eventId, title, fee, paymentQrUrl, upiId) {
        const modal = document.getElementById('paymentModal');
        if (!modal) return;

        document.getElementById('payEventId').value = eventId;
        document.getElementById('payEventTitle').innerText = title;
        document.getElementById('payAmountDisplay').innerText = '₹' + fee;
        document.getElementById('payButtonAmount').innerText = '₹' + fee;

        const qrBox = document.getElementById('payQrPreviewBox');
        const qrImg = document.getElementById('payQrImage');
        const upiEl = document.getElementById('payUpiIdText');
        if (qrBox && qrImg) {
            if (paymentQrUrl) {
                qrImg.src = paymentQrUrl;
                qrBox.style.display = 'block';
            } else {
                qrImg.src = '';
                qrBox.style.display = 'none';
            }
        }
        if (upiEl) {
            if (upiId) {
                upiEl.textContent = 'UPI ID: ' + upiId;
                upiEl.style.display = 'block';
            } else {
                upiEl.textContent = '';
                upiEl.style.display = 'none';
            }
        }

        const statusBox = document.getElementById('payStatusBox');
        if (statusBox) {
            statusBox.style.background = 'var(--primary-light)';
            statusBox.style.borderColor = '#bfdbfe';
            statusBox.style.color = '#1e40af';
        }

        openModal('paymentModal');
    };

    window.startRazorpayPayment = async function (e) {
        e.preventDefault();
        const eventId = parseInt(document.getElementById('payEventId')?.value || '0', 10);
        const phone = (document.getElementById('payPhoneInput')?.value || '').trim();
        const btn = document.getElementById('paySubmitBtn');
        const statusBox = document.getElementById('payStatusBox');

        if (!eventId) return;
        if (phone.replace(/\D/g, '').length < 10) {
            alert('Please enter a valid contact phone number (at least 10 digits).');
            return;
        }

        if (btn) btn.disabled = true;
        if (statusBox) {
            statusBox.textContent = 'Creating real-time Razorpay payment order...';
        }

        try {
            const ordResp = await fetch('razorpay_api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'create_order', event_id: eventId, phone: phone })
            });
            const ord = await ordResp.json();

            if (!ord.ok) {
                if (ord.ticket_url) {
                    window.location.href = ord.ticket_url;
                    return;
                }
                if (statusBox) {
                    statusBox.style.background = 'var(--danger-bg)';
                    statusBox.style.borderColor = '#fecaca';
                    statusBox.style.color = '#991b1b';
                    statusBox.textContent = ord.message || 'Unable to initiate payment.';
                }
                if (btn) btn.disabled = false;
                return;
            }

            if (typeof window.Razorpay === 'undefined') {
                if (statusBox) {
                    statusBox.style.background = 'var(--danger-bg)';
                    statusBox.style.borderColor = '#fecaca';
                    statusBox.style.color = '#991b1b';
                    statusBox.textContent = 'Razorpay Checkout SDK could not load. Please check your internet connection.';
                }
                if (btn) btn.disabled = false;
                return;
            }

            const rzp = new window.Razorpay({
                key: ord.key_id,
                amount: ord.amount_paise,
                currency: ord.currency || 'INR',
                name: 'LocalEvent Portal',
                description: ord.event_title,
                order_id: ord.order_id,
                prefill: {
                    name: ord.user_name || '',
                    email: ord.user_email || '',
                    contact: ord.user_phone || phone
                },
                theme: { color: '#2563eb' },
                handler: async function (response) {
                    if (statusBox) {
                        statusBox.style.background = 'var(--primary-light)';
                        statusBox.style.color = '#1e40af';
                        statusBox.textContent = 'Payment received! Verifying transaction and generating your QR pass...';
                    }
                    const verResp = await fetch('razorpay_api.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            action: 'verify_payment',
                            razorpay_order_id: response.razorpay_order_id,
                            razorpay_payment_id: response.razorpay_payment_id,
                            razorpay_signature: response.razorpay_signature
                        })
                    });
                    const ver = await verResp.json();
                    if (ver.ok && ver.ticket_url) {
                        window.location.href = ver.ticket_url;
                    } else {
                        if (statusBox) {
                            statusBox.style.background = 'var(--danger-bg)';
                            statusBox.style.color = '#991b1b';
                            statusBox.textContent = ver.message || 'Payment signature verification failed.';
                        }
                        if (btn) btn.disabled = false;
                    }
                },
                modal: {
                    ondismiss: function () {
                        if (btn) btn.disabled = false;
                        if (statusBox) {
                            statusBox.textContent = 'Payment cancelled. Click Pay whenever you are ready.';
                        }
                    }
                }
            });
            rzp.on('payment.failed', function (response) {
                if (btn) btn.disabled = false;
                if (statusBox) {
                    statusBox.style.background = 'var(--danger-bg)';
                    statusBox.style.borderColor = '#fecaca';
                    statusBox.style.color = '#991b1b';
                    const reason = response && response.error && response.error.description ? response.error.description : 'Payment failed. Please try again.';
                    statusBox.textContent = 'Payment failed: ' + reason;
                }
            });
            rzp.open();
        } catch (err) {
            if (statusBox) {
                statusBox.style.background = 'var(--danger-bg)';
                statusBox.style.color = '#991b1b';
                statusBox.textContent = 'Network error starting payment checkout.';
            }
            if (btn) btn.disabled = false;
        }
    };

    // 6. Star rating widget interaction in feedback form
    const starContainers = document.querySelectorAll('.star-rating-input');
    starContainers.forEach(function (container) {
        const stars = container.querySelectorAll('.star');
        const hiddenInput = container.querySelector('input[type="hidden"]');

        stars.forEach(function (star, index) {
            star.addEventListener('click', function () {
                const val = index + 1;
                hiddenInput.value = val;
                stars.forEach(function (s, i) {
                    if (i < val) {
                        s.classList.add('selected');
                    } else {
                        s.classList.remove('selected');
                    }
                });
            });
            star.addEventListener('mouseenter', function () {
                stars.forEach(function (s, i) {
                    if (i <= index) {
                        s.classList.add('hover');
                    } else {
                        s.classList.remove('hover');
                    }
                });
            });
            container.addEventListener('mouseleave', function () {
                stars.forEach(s => s.classList.remove('hover'));
            });
        });
    });

    // 7. Floating AI Chatbot Widget
    const chatHistory = [];
    const chatPanel = document.getElementById('chatbotPanel');
    const chatMessages = document.getElementById('chatbotMessages');
    const chatInput = document.getElementById('chatbotInput');
    const chatSendBtn = document.getElementById('chatbotSendBtn');
    const chatModeBadge = document.getElementById('chatbotModeBadge');
    const chatSuggestions = document.getElementById('chatbotSuggestions');

    window.toggleChatbot = function (forceState) {
        if (!chatPanel) return;
        const shouldOpen = typeof forceState === 'boolean' ? forceState : !chatPanel.classList.contains('open');
        chatPanel.classList.toggle('open', shouldOpen);
        chatPanel.setAttribute('aria-hidden', shouldOpen ? 'false' : 'true');
        if (shouldOpen && chatInput) {
            setTimeout(function () { chatInput.focus(); }, 100);
        }
    };

    function appendChatMessage(sender, text, links) {
        if (!chatMessages) return null;
        const wrap = document.createElement('div');
        wrap.className = 'chat-msg ' + sender;

        const bubble = document.createElement('div');
        bubble.className = 'chat-bubble';
        bubble.textContent = text;
        wrap.appendChild(bubble);

        if (Array.isArray(links) && links.length > 0) {
            const linksRow = document.createElement('div');
            linksRow.className = 'chat-links';
            links.forEach(function (item) {
                const a = document.createElement('a');
                a.className = 'chat-link-btn';
                a.href = item.url;
                a.textContent = item.label;
                linksRow.appendChild(a);
            });
            wrap.appendChild(linksRow);
        }

        chatMessages.appendChild(wrap);
        chatMessages.scrollTop = chatMessages.scrollHeight;
        return wrap;
    }

    function renderSuggestions(list) {
        if (!chatSuggestions || !Array.isArray(list)) return;
        chatSuggestions.innerHTML = '';
        list.forEach(function (label) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'chat-chip';
            btn.textContent = label;
            btn.addEventListener('click', function () {
                window.sendChatSuggestion(label);
            });
            chatSuggestions.appendChild(btn);
        });
    }

    async function sendChatMessage(text) {
        const clean = (text || '').trim();
        if (!clean || !chatMessages) return;

        appendChatMessage('user', clean, []);
        if (chatInput) chatInput.value = '';
        if (chatSendBtn) chatSendBtn.disabled = true;

        const typingNode = appendChatMessage('bot', 'Thinking...', []);

        try {
            const urlParams = new URLSearchParams(window.location.search);
            const currentPath = window.location.pathname || '';
            const contextPage = {
                path: currentPath,
                event_id: currentPath.includes('event.php') ? parseInt(urlParams.get('id') || '0', 10) : 0,
                club_id: currentPath.includes('club.php') ? parseInt(urlParams.get('id') || '0', 10) : 0
            };

            const resp = await fetch('chatbot.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ message: clean, history: chatHistory, context: contextPage })
            });
            const data = await resp.json();
            if (typingNode) typingNode.remove();

            const replyText = data.reply || 'Sorry, I could not generate a response.';
            appendChatMessage('bot', replyText, data.links || []);

            if (chatModeBadge) {
                chatModeBadge.textContent = data.mode === 'gemini' ? 'Gemini AI' : 'Local AI';
            }
            if (data.suggestions) {
                renderSuggestions(data.suggestions);
            }

            chatHistory.push({ role: 'user', text: clean });
            chatHistory.push({ role: 'model', text: replyText });
        } catch (err) {
            if (typingNode) typingNode.remove();
            appendChatMessage('bot', 'Unable to reach the assistant right now. Please try again.', []);
        } finally {
            if (chatSendBtn) chatSendBtn.disabled = false;
            if (chatInput) chatInput.focus();
        }
    }

    window.submitChatbotForm = function (e) {
        e.preventDefault();
        if (chatInput) {
            sendChatMessage(chatInput.value);
        }
    };

    window.sendChatSuggestion = function (text) {
        if (chatPanel && !chatPanel.classList.contains('open')) {
            window.toggleChatbot(true);
        }
        sendChatMessage(text);
    };

    // 8. Student Registration Email OTP & Validation
    let regEmailVerified = false;

    window.resetEmailVerificationUI = function () {
        regEmailVerified = false;
        const statusEl = document.getElementById('regOtpStatus');
        if (statusEl) {
            statusEl.style.color = '';
            statusEl.textContent = 'Enter your email and click "Send Code" to verify your email address.';
        }
    };

    window.sendRegEmailCode = async function () {
        const emailInput = document.getElementById('regEmailInput');
        const statusEl = document.getElementById('regOtpStatus');
        const btn = document.getElementById('sendOtpBtn');
        const email = emailInput ? emailInput.value.trim() : '';

        if (!email) {
            alert('Please enter your email address first.');
            if (emailInput) emailInput.focus();
            return;
        }

        if (btn) btn.disabled = true;
        if (statusEl) {
            statusEl.style.color = 'var(--ink-muted)';
            statusEl.textContent = 'Sending verification code...';
        }

        try {
            const resp = await fetch('verify_email_otp.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'send_code', email: email })
            });
            const data = await resp.json();
            if (data.ok) {
                if (statusEl) {
                    statusEl.style.color = 'var(--primary)';
                    statusEl.textContent = data.message;
                }
                const otpInput = document.getElementById('regOtpInput');
                if (otpInput) otpInput.focus();
            } else {
                if (statusEl) {
                    statusEl.style.color = 'var(--danger)';
                    statusEl.textContent = data.message || 'Could not send verification code.';
                }
            }
        } catch (err) {
            if (statusEl) {
                statusEl.style.color = 'var(--danger)';
                statusEl.textContent = 'Network error sending verification code.';
            }
        } finally {
            if (btn) btn.disabled = false;
        }
    };

    window.verifyRegEmailCode = async function () {
        const emailInput = document.getElementById('regEmailInput');
        const otpInput = document.getElementById('regOtpInput');
        const statusEl = document.getElementById('regOtpStatus');
        const btn = document.getElementById('verifyOtpBtn');
        const email = emailInput ? emailInput.value.trim() : '';
        const code = otpInput ? otpInput.value.trim() : '';

        if (!email || !code) {
            alert('Please enter both your email address and the 6-digit code.');
            return;
        }

        if (btn) btn.disabled = true;
        try {
            const resp = await fetch('verify_email_otp.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'verify_code', email: email, code: code })
            });
            const data = await resp.json();
            if (data.ok) {
                regEmailVerified = true;
                if (statusEl) {
                    statusEl.style.color = 'var(--success)';
                    statusEl.textContent = '✓ ' + data.message;
                }
            } else {
                regEmailVerified = false;
                if (statusEl) {
                    statusEl.style.color = 'var(--danger)';
                    statusEl.textContent = data.message || 'Verification failed.';
                }
            }
        } catch (err) {
            if (statusEl) {
                statusEl.style.color = 'var(--danger)';
                statusEl.textContent = 'Error verifying code.';
            }
        } finally {
            if (btn) btn.disabled = false;
        }
    };

    const regPwd = document.getElementById('regPasswordInput');
    const regConfirmPwd = document.getElementById('regConfirmPasswordInput');
    const regMatchHint = document.getElementById('regPwdMatchHint');
    function updatePwdMatchHint() {
        if (!regPwd || !regConfirmPwd || !regMatchHint) return;
        if (!regConfirmPwd.value) {
            regMatchHint.textContent = '';
            return;
        }
        if (regPwd.value === regConfirmPwd.value) {
            regMatchHint.style.color = 'var(--success)';
            regMatchHint.textContent = '✓ Passwords match';
        } else {
            regMatchHint.style.color = 'var(--danger)';
            regMatchHint.textContent = 'Passwords do not match';
        }
    }
    if (regPwd) regPwd.addEventListener('input', updatePwdMatchHint);
    if (regConfirmPwd) regConfirmPwd.addEventListener('input', updatePwdMatchHint);

    const regCollegeIdInput = document.getElementById('regCollegeIdInput');
    const regIdPreviewBox = document.getElementById('regIdPreviewBox');
    const regIdPreviewImg = document.getElementById('regIdPreviewImg');
    if (regCollegeIdInput && regIdPreviewBox && regIdPreviewImg) {
        regCollegeIdInput.addEventListener('change', function () {
            const file = regCollegeIdInput.files && regCollegeIdInput.files[0];
            if (!file) {
                regIdPreviewBox.style.display = 'none';
                regIdPreviewImg.src = '';
                return;
            }
            const reader = new FileReader();
            reader.onload = function (ev) {
                regIdPreviewImg.src = ev.target.result;
                regIdPreviewBox.style.display = 'block';
            };
            reader.readAsDataURL(file);
        });
    }

    window.validateStudentRegisterForm = function () {
        const nameEl = document.getElementById('regNameInput');
        const phoneEl = document.getElementById('regPhoneInput');
        const deptEl = document.getElementById('regDeptInput');
        const otpEl = document.getElementById('regOtpInput');
        const idCardEl = document.getElementById('regCollegeIdInput');
        if (nameEl && nameEl.value.trim().length < 4) {
            alert('Full name must be at least 4 characters.');
            nameEl.focus();
            return false;
        }
        if (phoneEl) {
            const digits = phoneEl.value.replace(/\D/g, '');
            if (digits.length < 10) {
                alert('Please enter a valid phone number (at least 10 digits).');
                phoneEl.focus();
                return false;
            }
        }
        if (deptEl && deptEl.value.trim().length < 2) {
            alert('Department is required.');
            deptEl.focus();
            return false;
        }
        if (otpEl && !/^\d{6}$/.test(otpEl.value.trim()) && !regEmailVerified) {
            alert('Please enter the 6-digit email verification code and verify your email.');
            otpEl.focus();
            return false;
        }
        if (regPwd && regConfirmPwd && regPwd.value !== regConfirmPwd.value) {
            alert('Password and Confirm Password do not match.');
            regConfirmPwd.focus();
            return false;
        }
        if (idCardEl && (!idCardEl.files || idCardEl.files.length === 0)) {
            alert('Please upload your College Identity Card image.');
            idCardEl.focus();
            return false;
        }
        return true;
    };

    window.submitForgotPasswordRequest = async function (e, inputId, statusId, btnId) {
        if (e && e.preventDefault) e.preventDefault();
        const emailInput = document.getElementById(inputId);
        const statusEl = document.getElementById(statusId);
        const btn = document.getElementById(btnId);
        const email = emailInput ? emailInput.value.trim() : '';

        if (!email) {
            alert('Please enter your registered email address.');
            if (emailInput) emailInput.focus();
            return;
        }

        if (btn) btn.disabled = true;
        if (statusEl) {
            statusEl.style.color = 'var(--ink-muted)';
            statusEl.textContent = 'Sending password reset verification link...';
        }

        try {
            const resp = await fetch('forgot_password.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ email: email })
            });
            const data = await resp.json();
            if (statusEl) {
                statusEl.style.color = data.ok ? 'var(--success)' : 'var(--danger)';
                statusEl.textContent = (data.ok ? '✓ ' : '') + (data.message || 'Request processed.');
            }
        } catch (err) {
            if (statusEl) {
                statusEl.style.color = 'var(--danger)';
                statusEl.textContent = 'Network error sending reset verification link.';
            }
        } finally {
            if (btn) btn.disabled = false;
        }
    };

    // 9. Interactive Color Theme Switcher, Live Toast, Animated Counters & Dashboard Live Search
    const themeLabels = {
        aurora: 'Aurora Blue',
        violet: 'Electric Violet',
        emerald: 'Emerald Mint',
        sunset: 'Sunset Coral',
        ocean: 'Ocean Cyan'
    };
    let toastTimer = null;

    window.showInteractiveToast = function (msg) {
        const toast = document.getElementById('interactiveToast');
        if (!toast) return;
        toast.textContent = msg;
        toast.classList.add('show');
        if (toastTimer) clearTimeout(toastTimer);
        toastTimer = setTimeout(function () {
            toast.classList.remove('show');
        }, 2400);
    };

    window.setPortalTheme = function (themeName, silent) {
        const valid = ['aurora', 'violet', 'emerald', 'sunset', 'ocean'].includes(themeName) ? themeName : 'aurora';
        if (valid === 'aurora') {
            document.documentElement.removeAttribute('data-theme');
        } else {
            document.documentElement.setAttribute('data-theme', valid);
        }
        try {
            localStorage.setItem('le_theme', valid);
        } catch (e) {}

        document.querySelectorAll('.theme-dot').forEach(function (dot) {
            dot.classList.toggle('active', dot.getAttribute('data-theme-choice') === valid);
        });
        if (!silent) {
            window.showInteractiveToast('🎨 Theme switched to ' + (themeLabels[valid] || valid));
        }
    };

    try {
        window.setPortalTheme(localStorage.getItem('le_theme') || 'aurora', true);
    } catch (e) {}

    // Hero Quick Category Chips jump cleanly to #events and trigger matching filter
    document.querySelectorAll('.hero-quick-chip[data-jump-category]').forEach(function (chip) {
        chip.addEventListener('click', function () {
            const cat = chip.getAttribute('data-jump-category');
            const pill = document.querySelector('.filter-pill[data-category="' + cat + '"]');
            if (pill) pill.click();
            const evSec = document.getElementById('events');
            if (evSec) evSec.scrollIntoView({ behavior: 'smooth' });
        });
    });

    // Subtle Count-Up Animation for numeric stat counters (hero & dashboard headers)
    document.querySelectorAll('.hero-stat-item b, .dashboard-header .stat-box b').forEach(function (el) {
        const raw = el.textContent.trim();
        const match = raw.match(/^(₹?)(\d[\d,]*)$/);
        if (!match) return;
        const prefix = match[1] || '';
        const target = parseInt(match[2].replace(/,/g, ''), 10);
        if (!target || target <= 0) return;

        const duration = 550;
        const startTime = performance.now();
        function step(now) {
            const p = Math.min(1, (now - startTime) / duration);
            const eased = 1 - Math.pow(1 - p, 3);
            const currentVal = Math.round(target * eased);
            el.textContent = prefix + currentVal.toLocaleString();
            if (p < 1) {
                requestAnimationFrame(step);
            } else {
                el.textContent = raw;
            }
        }
        requestAnimationFrame(step);
    });

    // Shared Live Search Helper for Dashboard Tables
    function bindTableLiveFilter(inputId, rowSelector) {
        const input = document.getElementById(inputId);
        if (!input) return;
        input.addEventListener('input', function () {
            const q = input.value.toLowerCase().trim();
            document.querySelectorAll(rowSelector).forEach(function (row) {
                const hay = (row.getAttribute('data-search') || row.textContent || '').toLowerCase();
                row.style.display = (!q || hay.includes(q)) ? '' : 'none';
            });
        });
    }
    bindTableLiveFilter('orgEventSearch', '.org-event-row');
    bindTableLiveFilter('orgStudentSearch', '.org-student-row');

    // Floating Back-to-Top button
    const scrollBtn = document.getElementById('scrollTopBtn');
    if (scrollBtn) {
        window.addEventListener('scroll', function () {
            scrollBtn.classList.toggle('visible', window.scrollY > 360);
        }, { passive: true });
    }

    // 10. Mobile Responsive Nav Toggle & Active Scroll Indicator
    const mobileToggle = document.getElementById('mobileNavToggle');
    const primaryNav = document.getElementById('primaryNavLinks');
    if (mobileToggle && primaryNav) {
        mobileToggle.addEventListener('click', function () {
            const isOpen = primaryNav.classList.toggle('open');
            mobileToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        });
        primaryNav.querySelectorAll('a, button').forEach(function (el) {
            el.addEventListener('click', function () {
                if (window.innerWidth <= 980 && !el.classList.contains('theme-dot')) {
                    primaryNav.classList.remove('open');
                    mobileToggle.setAttribute('aria-expanded', 'false');
                }
            });
        });
    }

    const navScrollLinks = document.querySelectorAll('.nav-scroll-link[data-nav-section]');
    if (navScrollLinks.length && 'IntersectionObserver' in window) {
        const navObserver = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    const secId = entry.target.id;
                    navScrollLinks.forEach(function (lnk) {
                        lnk.classList.toggle('active', lnk.getAttribute('data-nav-section') === secId);
                    });
                }
            });
        }, { rootMargin: '-35% 0px -55% 0px' });

        navScrollLinks.forEach(function (lnk) {
            const target = document.getElementById(lnk.getAttribute('data-nav-section'));
            if (target) navObserver.observe(target);
        });
    }

    // 11. Accessible FAQ Accordion
    document.querySelectorAll('.faq-question').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const item = btn.closest('.faq-item');
            if (!item) return;
            const willOpen = !item.classList.contains('open');
            document.querySelectorAll('.faq-item.open').forEach(function (other) {
                other.classList.remove('open');
                const oBtn = other.querySelector('.faq-question');
                if (oBtn) oBtn.setAttribute('aria-expanded', 'false');
            });
            item.classList.toggle('open', willOpen);
            btn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
        });
    });

    // 12. Subtle Skeleton Shimmer Pulse When Changing Event Filters
    const skeletonEl = document.getElementById('eventsSkeletonLoader');
    const gridEl = document.getElementById('eventsGridContainer');
    let skelTimer = null;
    function flashSkeletonTransition() {
        if (!skeletonEl || !gridEl) return;
        skeletonEl.style.display = 'grid';
        gridEl.style.opacity = '0.35';
        if (skelTimer) clearTimeout(skelTimer);
        skelTimer = setTimeout(function () {
            skeletonEl.style.display = 'none';
            gridEl.style.opacity = '1';
        }, 160);
    }
    [priceFilter, timeFilter, sortFilter].forEach(function (sel) {
        if (sel) sel.addEventListener('change', flashSkeletonTransition);
    });
    categoryPills.forEach(function (pill) {
        pill.addEventListener('click', flashSkeletonTransition);
    });

    // 13. Lightweight Table Pagination + Integrated Search (for Admin & Organizer tables)
    function initTablePagination(tableId, pagerId, pageSize, searchInputId) {
        const table = document.getElementById(tableId);
        const pager = document.getElementById(pagerId);
        const searchEl = searchInputId ? document.getElementById(searchInputId) : null;
        if (!table) return;
        const tbody = table.querySelector('tbody');
        if (!tbody) return;
        const rows = Array.from(tbody.querySelectorAll('tr'));
        let currentPage = 1;

        function renderView() {
            const q = searchEl ? searchEl.value.toLowerCase().trim() : '';
            if (q !== '') {
                rows.forEach(function (r) {
                    const hay = (r.getAttribute('data-search') || r.textContent || '').toLowerCase();
                    r.style.display = hay.includes(q) ? '' : 'none';
                });
                if (pager) pager.style.display = 'none';
                return;
            }
            if (!pager || rows.length <= pageSize) {
                rows.forEach(function (r) { r.style.display = ''; });
                if (pager) pager.style.display = 'none';
                return;
            }
            pager.style.display = 'flex';
            const totalPages = Math.ceil(rows.length / pageSize);
            if (currentPage > totalPages) currentPage = totalPages;
            const start = (currentPage - 1) * pageSize;
            const end = start + pageSize;
            rows.forEach(function (r, idx) {
                r.style.display = (idx >= start && idx < end) ? '' : 'none';
            });
            pager.innerHTML = '';
            const info = document.createElement('span');
            info.className = 'table-pager-info';
            info.textContent = 'Showing ' + (start + 1) + '–' + Math.min(end, rows.length) + ' of ' + rows.length;
            pager.appendChild(info);

            const prevBtn = document.createElement('button');
            prevBtn.type = 'button';
            prevBtn.className = 'btn btn-outline btn-sm';
            prevBtn.textContent = '← Prev';
            prevBtn.disabled = currentPage === 1;
            prevBtn.onclick = function () { currentPage--; renderView(); };

            const nextBtn = document.createElement('button');
            nextBtn.type = 'button';
            nextBtn.className = 'btn btn-outline btn-sm';
            nextBtn.textContent = 'Next →';
            nextBtn.disabled = currentPage === totalPages;
            nextBtn.onclick = function () { currentPage++; renderView(); };

            pager.appendChild(prevBtn);
            pager.appendChild(nextBtn);
        }

        if (searchEl) {
            searchEl.addEventListener('input', function () {
                currentPage = 1;
                renderView();
            });
        }
        renderView();
    }

    initTablePagination('allCampusEventsTable', 'allEventsPager', 12, 'adminEventSearch');
    initTablePagination('userDirectoryTable', 'usersPager', 15, 'userDirectorySearch');
    initTablePagination('adminPaymentsTable', 'paymentsPager', 15, null);
});
