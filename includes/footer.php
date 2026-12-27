<?php
/**
 * LocalEvent Portal - Global Footer & Common Modals
 */
?>
<footer class="site-footer">
    <div class="footer-grid">
        <div class="footer-brand-col">
            <div class="brand" style="margin-bottom: 12px;">
                <span class="brand-logo-icon">✦</span>
                <span style="color: #ffffff;">Local<span class="accent">Event</span></span>
            </div>
            <p class="footer-tagline">
                A modern campus event discovery and club management platform connecting students, student chapters, and administrators in real time.
            </p>
            <div class="footer-pill-row">
                <span class="footer-trust-pill">⚡ Razorpay Checkout</span>
                <span class="footer-trust-pill">🎟️ Instant QR Passes</span>
                <span class="footer-trust-pill">🤖 Gemini Campus AI</span>
            </div>
        </div>

        <div class="footer-col">
            <h4>Discovery</h4>
            <a href="index.php#trending">Trending Events</a>
            <a href="index.php#events">Upcoming Events</a>
            <a href="index.php#clubs">Explore Clubs</a>
            <a href="index.php#how-it-works">How It Works</a>
            <a href="index.php#faq">FAQ</a>
        </div>

        <div class="footer-col">
            <h4>Workspaces</h4>
            <a href="dashboard.php">My Dashboard</a>
            <a href="invitations.php">Invitations &amp; RSVP</a>
            <a href="messages.php">Inbox &amp; Messages</a>
            <a href="notifications.php">Notifications</a>
            <a href="profile.php">Account Settings</a>
        </div>

        <div class="footer-col">
            <h4>Platform &amp; Access</h4>
            <?php if ($current_user): ?>
                <a href="profile.php">Signed in as <?= e($current_user['name']) ?></a>
                <?php if (has_role(['organizer', 'admin'])): ?>
                    <a href="analytics.php">Analytics &amp; Reports</a>
                    <a href="checkin.php">QR Gate Check-in</a>
                <?php endif; ?>
                <a href="index.php?action=logout">Sign Out</a>
            <?php else: ?>
                <a href="#" onclick="event.preventDefault(); openModal('authModal'); setAuthMode('login');">Sign In</a>
                <a href="#" onclick="event.preventDefault(); openModal('authModal'); setAuthMode('register');">Student Registration</a>
                <a href="reset_password.php">Forgot Password</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="footer-bottom">
        <span>&copy; <?= date('Y') ?> LocalEvent Campus Portal. All rights reserved.</span>
        <span>Built for verified student communities &amp; campus chapters.</span>
    </div>
</footer>

<!-- Authentication Modal (Sign In / Register) -->
<div id="authModal" class="modal-overlay">
    <div class="modal-container">
        <div class="modal-header">
            <h3 id="authModalTitle">Welcome to LocalEvent</h3>
            <button type="button" class="modal-close-btn" onclick="closeModal('authModal')">&times;</button>
        </div>
        <div class="modal-body tabs-container">
            <div class="dashboard-nav-tabs" style="margin-bottom: 20px;">
                <button type="button" class="tab-btn active" data-tab-target="loginTabPanel" onclick="setAuthMode('login')">Sign In</button>
                <button type="button" class="tab-btn" data-tab-target="registerTabPanel" onclick="setAuthMode('register')">Create Account</button>
            </div>

            <!-- Login Panel -->
            <div id="loginTabPanel" class="tab-content active">
                <form action="index.php" method="POST">
                    <input type="hidden" name="auth_action" value="login">
                    <input type="hidden" name="redirect_back" value="<?= e($_SERVER['REQUEST_URI'] ?? 'index.php') ?>">

                    <div class="form-group">
                        <label>Email Address</label>
                        <input type="email" name="email" id="loginEmailInput" class="form-control" placeholder="name@example.com" required>
                    </div>

                    <div class="form-group">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                            <label style="margin-bottom: 0;">Password</label>
                            <button type="button" onclick="setAuthMode('forgot')" style="background: none; border: none; padding: 0; color: var(--primary); font-size: 12px; font-weight: 700; cursor: pointer;">Forgot Password?</button>
                        </div>
                        <input type="password" name="password" id="loginPasswordInput" class="form-control" placeholder="Enter your password" required>
                    </div>

                    <button type="submit" class="btn btn-primary full-width" style="margin-top: 10px;">Sign In</button>
                </form>
            </div>

            <!-- Register Panel (Strictly Student Role + Email Verification + College ID Card + Admin Approval) -->
            <div id="registerTabPanel" class="tab-content">
                <form action="index.php" method="POST" enctype="multipart/form-data" id="studentRegisterForm" onsubmit="return validateStudentRegisterForm()">
                    <input type="hidden" name="auth_action" value="register">
                    <input type="hidden" name="redirect_back" value="<?= e($_SERVER['REQUEST_URI'] ?? 'index.php') ?>">

                    <div style="background: var(--primary-light); border: 1px solid #bfdbfe; border-radius: var(--radius-sm); padding: 10px 12px; font-size: 12px; color: #1e40af; margin-bottom: 14px;">
                        🎓 Registering as: <b>Student / Attendee</b> <span style="color: var(--ink-muted);">(Requires College ID verification &amp; Campus Admin approval)</span>
                    </div>

                    <div class="form-group">
                        <label>Full Name (min. 4 characters) *</label>
                        <input type="text" name="name" id="regNameInput" minlength="4" class="form-control" placeholder="e.g. Rahul Sharma" required>
                    </div>

                    <div class="form-group">
                        <label>Specific Email Address *</label>
                        <div style="display: flex; gap: 8px; align-items: center;">
                            <input type="email" name="email" id="regEmailInput" class="form-control" placeholder="you@college.edu" required oninput="resetEmailVerificationUI()">
                            <button type="button" id="sendOtpBtn" class="btn btn-secondary btn-sm" style="white-space: nowrap;" onclick="sendRegEmailCode()">Send Code</button>
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Email Verification Code (6-Digit OTP) *</label>
                        <div style="display: flex; gap: 8px; align-items: center;">
                            <input type="text" name="email_code" id="regOtpInput" maxlength="6" pattern="\d{6}" class="form-control" placeholder="Enter 6-digit code" required>
                            <button type="button" id="verifyOtpBtn" class="btn btn-outline btn-sm" style="white-space: nowrap;" onclick="verifyRegEmailCode()">Verify Code</button>
                        </div>
                        <p id="regOtpStatus" class="form-hint" style="margin-top: 6px;">Enter your email and click "Send Code" to verify your email address.</p>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>Phone Number *</label>
                            <input type="tel" name="phone" id="regPhoneInput" class="form-control" placeholder="+91 98765 43210" required>
                        </div>
                        <div class="form-group">
                            <label>Department *</label>
                            <input type="text" name="department" id="regDeptInput" minlength="2" class="form-control" placeholder="e.g. CSE / ECE" required>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>Password (min. 6 characters) *</label>
                            <input type="password" name="password" id="regPasswordInput" minlength="6" class="form-control" placeholder="Create password" required>
                        </div>
                        <div class="form-group">
                            <label>Confirm Password *</label>
                            <input type="password" name="confirm_password" id="regConfirmPasswordInput" minlength="6" class="form-control" placeholder="Re-enter password" required>
                        </div>
                    </div>
                    <p id="regPwdMatchHint" class="form-hint" style="margin-top: -8px; margin-bottom: 12px;"></p>

                    <div class="form-group" style="background: var(--surface-alt); border: 1px dashed var(--line-strong); border-radius: var(--radius-sm); padding: 12px;">
                        <label>Upload Your College Identity Card (College ID) *</label>
                        <input type="file" name="college_id_card" id="regCollegeIdInput" accept="image/*" class="form-control" required>
                        <p class="form-hint" style="margin-top: 6px; margin-bottom: 0;">
                            Upload a clear photo of your college ID card (JPG, PNG, WEBP, max 5MB). Sent to Campus Admin to verify you belong to our college.
                        </p>
                        <div id="regIdPreviewBox" style="display: none; margin-top: 10px; text-align: center;">
                            <img id="regIdPreviewImg" src="" alt="College ID Preview" style="max-height: 120px; border-radius: 8px; border: 1px solid var(--line); margin: 0 auto;">
                        </div>
                    </div>

                    <button type="submit" id="regSubmitBtn" class="btn btn-primary full-width" style="margin-top: 6px;">Submit Registration for Admin Approval</button>
                </form>
            </div>

            <!-- Forgot Password Panel -->
            <div id="forgotPasswordPanel" class="tab-content">
                <p style="font-size: 13px; color: var(--ink-muted); margin-bottom: 14px; line-height: 1.5;">
                    Enter your registered email address and we will send a verification link so you can safely reset your password.
                </p>
                <form onsubmit="submitForgotPasswordRequest(event, 'modalForgotEmailInput', 'modalForgotStatus', 'modalForgotBtn')">
                    <div class="form-group">
                        <label>Registered Email Address *</label>
                        <input type="email" id="modalForgotEmailInput" class="form-control" placeholder="name@example.com" required>
                    </div>
                    <p id="modalForgotStatus" class="form-hint" style="margin-bottom: 14px;"></p>
                    <button type="submit" id="modalForgotBtn" class="btn btn-primary full-width">Send Verification Link</button>
                </form>
                <div style="text-align: center; margin-top: 14px;">
                    <button type="button" onclick="setAuthMode('login')" style="background: none; border: none; color: var(--primary); font-size: 13px; font-weight: 700; cursor: pointer;">&larr; Back to Sign In</button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Real-Time Razorpay Payment Checkout Modal -->
<div id="paymentModal" class="modal-overlay">
    <div class="modal-container">
        <div class="modal-header">
            <h3>Complete Event Payment</h3>
            <button type="button" class="modal-close-btn" onclick="closeModal('paymentModal')">&times;</button>
        </div>
        <div class="modal-body">
            <div style="background: var(--surface-alt); padding: 16px; border-radius: var(--radius-sm); margin-bottom: 16px;">
                <p style="font-size: 13px; color: var(--ink-muted);">Event:</p>
                <b id="payEventTitle" style="font-size: 16px; color: var(--ink);">Event Name</b>
                <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 12px; border-top: 1px solid var(--line); padding-top: 10px;">
                    <span style="font-size: 14px; font-weight: 700;">Total Amount:</span>
                    <b id="payAmountDisplay" style="font-size: 20px; color: var(--primary);">₹0</b>
                </div>
            </div>

            <div id="payQrPreviewBox" style="display: none; text-align: center; background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-sm); padding: 14px; margin-bottom: 16px;">
                <p style="font-size: 12px; font-weight: 700; color: var(--ink-muted); margin-bottom: 8px;">Organizer Uploaded Event Payment QR</p>
                <img id="payQrImage" src="" alt="Organizer Payment QR" style="max-width: 180px; max-height: 180px; border-radius: var(--radius-sm); border: 1px solid var(--line); margin: 0 auto;">
                <p id="payUpiIdText" style="display: none; font-size: 12px; font-family: monospace; color: var(--primary); font-weight: 700; margin-top: 8px;"></p>
            </div>

            <form id="razorpayCheckoutForm" onsubmit="startRazorpayPayment(event)">
                <input type="hidden" id="payEventId" value="">

                <div class="form-group">
                    <label>Attendee Contact Phone *</label>
                    <input type="tel" id="payPhoneInput" class="form-control" value="<?= e($current_user['phone'] ?? '') ?>" placeholder="+91 98765 43210" required>
                </div>

                <div id="payStatusBox" style="background: var(--primary-light); border: 1px solid #bfdbfe; padding: 12px; border-radius: var(--radius-sm); margin-bottom: 16px; font-size: 12px; color: #1e40af;">
                    ⚡ <b>Real-Time Razorpay Checkout:</b> Clicking below opens Razorpay&apos;s live payment interface (UPI QR, GPay, PhonePe, Cards, NetBanking). Once payment succeeds, your QR ticket pass is issued automatically!
                </div>

                <button type="submit" id="paySubmitBtn" class="btn btn-primary full-width btn-lg">
                    Pay <span id="payButtonAmount">₹0</span> via Razorpay &amp; Get QR Pass
                </button>
            </form>
        </div>
    </div>
</div>

<!-- Interactive Toast & Scroll-to-Top -->
<div id="interactiveToast" class="interactive-toast no-print" aria-live="polite"></div>
<button type="button" id="scrollTopBtn" class="scroll-top-btn no-print" onclick="window.scrollTo({top: 0, behavior: 'smooth'})" aria-label="Back to top">&uarr;</button>

<!-- Floating AI Chatbot Widget -->
<div class="chatbot-launcher no-print">
    <button type="button" id="chatbotToggleBtn" class="chatbot-fab" onclick="toggleChatbot()" aria-label="Open Campus AI Assistant">
        <span>🤖</span>
        <span>Ask Campus AI</span>
    </button>
</div>

<div id="chatbotPanel" class="chatbot-panel no-print" aria-hidden="true">
    <div class="chatbot-header">
        <div>
            <div style="font-weight: 800; font-size: 14px; display: flex; align-items: center; gap: 6px;">
                <span>🤖 LocalEvent AI</span>
                <span id="chatbotModeBadge" class="chatbot-mode-pill">Ready</span>
            </div>
            <div style="font-size: 11px; color: #cbd5e1;">Ask about events, clubs, tickets &amp; check-in</div>
        </div>
        <button type="button" class="chatbot-close" onclick="toggleChatbot(false)" aria-label="Close">&times;</button>
    </div>

    <div id="chatbotMessages" class="chatbot-messages">
        <div class="chat-msg bot">
            <div class="chat-bubble">
                Hi <?= $current_user ? e($current_user['name']) : 'there' ?>! Ask me about upcoming events, free workshops, student clubs, or your QR tickets.
            </div>
        </div>
    </div>

    <div id="chatbotSuggestions" class="chatbot-suggestions">
        <button type="button" class="chat-chip" onclick="sendChatSuggestion('Upcoming events')">Upcoming events</button>
        <button type="button" class="chat-chip" onclick="sendChatSuggestion('Free events')">Free events</button>
        <button type="button" class="chat-chip" onclick="sendChatSuggestion('Active clubs')">Active clubs</button>
        <button type="button" class="chat-chip" onclick="sendChatSuggestion('My tickets')">My tickets</button>
    </div>

    <form id="chatbotForm" class="chatbot-input-row" onsubmit="submitChatbotForm(event)">
        <input type="text" id="chatbotInput" class="form-control" placeholder="Ask anything about campus events..." autocomplete="off" required>
        <button type="submit" id="chatbotSendBtn" class="btn btn-primary btn-sm">Send</button>
    </form>
</div>

<!-- Razorpay Checkout SDK & Interactive Scripts -->
<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<script src="assets/js/main.js?v=14"></script>
<script>
function setAuthMode(mode) {
    const titleEl = document.getElementById('authModalTitle');
    if (mode === 'forgot') {
        if (titleEl) titleEl.innerText = 'Reset Your Password';
        const loginEmail = document.getElementById('loginEmailInput');
        const forgotEmail = document.getElementById('modalForgotEmailInput');
        if (loginEmail && forgotEmail && loginEmail.value.trim() && !forgotEmail.value.trim()) {
            forgotEmail.value = loginEmail.value.trim();
        }
        const statusEl = document.getElementById('modalForgotStatus');
        if (statusEl) statusEl.textContent = '';
        if (typeof window.activateTab === 'function') {
            window.activateTab('forgotPasswordPanel');
        }
        if (forgotEmail) forgotEmail.focus();
        return;
    }

    if (titleEl) {
        titleEl.innerText = mode === 'login' ? 'Sign In to LocalEvent' : 'Join LocalEvent';
    }
    const targetId = mode === 'register' ? 'registerTabPanel' : 'loginTabPanel';
    if (typeof window.activateTab === 'function') {
        window.activateTab(targetId);
    }
}

function switchAuthTab(tabName) {
    if (tabName === 'registerTab') {
        setAuthMode('register');
    } else if (tabName === 'forgotTab') {
        setAuthMode('forgot');
    } else {
        setAuthMode('login');
    }
}
</script>
</body>
</html>
