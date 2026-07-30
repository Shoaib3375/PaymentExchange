/* AGIO Admin — shared state & utilities.
   Every admin-*.html page includes this file, so actions taken on one
   page (approve an exchange, ban a user, disable a currency…) are
   reflected on every other page via localStorage. */

const AGIO_KEY = 'agioAdminState';

const AGIO_SEED = {
  users: [
    { id: 'U-1001', name: 'Shoaib Ahmed', email: 'shoaib@example.com', country: 'Bangladesh', kyc: 'Approved', status: 'Active', exchangeCount: 42, balance: 5240 },
    { id: 'U-1002', name: 'Farah Islam', email: 'farah@example.com', country: 'Bangladesh', kyc: 'Pending', status: 'Active', exchangeCount: 8, balance: 980 },
    { id: 'U-1003', name: 'Michael Chen', email: 'mchen@example.com', country: 'United States', kyc: 'Approved', status: 'Active', exchangeCount: 116, balance: 21400 },
    { id: 'U-1004', name: 'Priya Nair', email: 'priya@example.com', country: 'India', kyc: 'Rejected', status: 'Suspended', exchangeCount: 3, balance: 120 },
    { id: 'U-1005', name: 'Omar Haddad', email: 'omar@example.com', country: 'UAE', kyc: 'Approved', status: 'Active', exchangeCount: 61, balance: 8300 },
    { id: 'U-1006', name: 'Elena Petrova', email: 'elena@example.com', country: 'Germany', kyc: 'Pending', status: 'Active', exchangeCount: 14, balance: 2100 },
    { id: 'U-1007', name: 'James Cole', email: 'jcole@example.com', country: 'United Kingdom', kyc: 'Approved', status: 'Banned', exchangeCount: 5, balance: 0 },
  ],
  currencies: [
    { code: 'USD', name: 'US Dollar', rate: 1.0000, reserve: 480000, minBuy: 10, maxBuy: 50000, buyFee: 1.5, sellFee: 1.2, status: 'Active' },
    { code: 'EUR', name: 'Euro', rate: 0.9241, reserve: 210000, minBuy: 10, maxBuy: 40000, buyFee: 1.5, sellFee: 1.2, status: 'Active' },
    { code: 'GBP', name: 'British Pound', rate: 0.7871, reserve: 95000, minBuy: 10, maxBuy: 30000, buyFee: 1.6, sellFee: 1.3, status: 'Active' },
    { code: 'JPY', name: 'Japanese Yen', rate: 157.42, reserve: 6200000, minBuy: 1000, maxBuy: 4000000, buyFee: 1.4, sellFee: 1.1, status: 'Active' },
    { code: 'BTC', name: 'Bitcoin', rate: 0.0000156, reserve: 4.2, minBuy: 10, maxBuy: 20000, buyFee: 1.8, sellFee: 1.5, status: 'Active' },
    { code: 'BDT', name: 'Bangladeshi Taka', rate: 121.4, reserve: 3000000, minBuy: 500, maxBuy: 500000, buyFee: 1.2, sellFee: 1.0, status: 'Disabled' },
  ],
  exchanges: [
    { id: 'AGIO-7841-0092', user: 'Shoaib Ahmed', from: 'USD', to: 'EUR', amount: '500.00', fee: '7.50', method: 'Bank Transfer', status: 'Pending', date: 'Jul 17' },
    { id: 'AGIO-7839-0088', user: 'Farah Islam', from: 'GBP', to: 'USD', amount: '340.00', fee: '2.10', method: 'Card', status: 'Pending', date: 'Jul 17' },
    { id: 'AGIO-7825-0071', user: 'Michael Chen', from: 'BTC', to: 'USD', amount: '0.045', fee: '0.0006', method: 'Crypto', status: 'Approved', date: 'Jul 16' },
    { id: 'AGIO-7801-0059', user: 'Omar Haddad', from: 'USD', to: 'JPY', amount: '800.00', fee: '12.00', method: 'Mobile Wallet', status: 'Completed', date: 'Jul 15' },
    { id: 'AGIO-7788-0044', user: 'Elena Petrova', from: 'EUR', to: 'GBP', amount: '260.00', fee: '4.30', method: 'Bank Transfer', status: 'Rejected', date: 'Jul 14' },
    { id: 'AGIO-7770-0031', user: 'Priya Nair', from: 'USD', to: 'INR', amount: '150.00', fee: '2.25', method: 'Card', status: 'Pending', date: 'Jul 17' },
    { id: 'AGIO-7765-0028', user: 'Shoaib Ahmed', from: 'EUR', to: 'USD', amount: '900.00', fee: '10.80', method: 'Bank Transfer', status: 'Completed', date: 'Jul 13' },
  ],
  kycs: [
    { id: 'K-501', user: 'Farah Islam', doc: 'National ID + Selfie', submitted: 'Jul 15', status: 'Pending' },
    { id: 'K-502', user: 'Elena Petrova', doc: 'Passport + Address Proof', submitted: 'Jul 16', status: 'Pending' },
    { id: 'K-503', user: 'Priya Nair', doc: 'Driving License', submitted: 'Jul 12', status: 'Pending' },
    { id: 'K-504', user: 'Omar Haddad', doc: 'National ID', submitted: 'Jul 10', status: 'Approved' },
  ],
  payments: [
    { id: 'P-1', name: 'First Ledger Bank', currency: 'USD', account: '0021 4487 902', instructions: 'Include reference in memo.', status: 'Active' },
    { id: 'P-2', name: 'Card Gateway', currency: 'ALL', account: 'stripe-gw-agio', instructions: 'Visa, Mastercard, Amex.', status: 'Active' },
    { id: 'P-3', name: 'Mobile Wallet', currency: 'BDT', account: '01890 000 214', instructions: 'Send Money only, not Cash Out.', status: 'Active' },
    { id: 'P-4', name: 'Crypto Deposit (BTC)', currency: 'BTC', account: 'bc1qag9m4x2k7pqel0sdf8t3', instructions: '2 confirmations required.', status: 'Disabled' },
  ],
  tickets: [
    { id: 'T-301', user: 'Farah Islam', subject: 'KYC document rejected — why?', status: 'Open', messages: [{ from: 'user', text: 'My address proof was rejected but I re-uploaded the same file. Can someone check?' }] },
    { id: 'T-300', user: 'Michael Chen', subject: 'Bank transfer delayed', status: 'Open', messages: [{ from: 'user', text: 'Sent USD 3 days ago, still pending. Reference AGIO-7712.' }] },
    { id: 'T-298', user: 'Priya Nair', subject: 'Cannot withdraw', status: 'Closed', messages: [{ from: 'user', text: 'Withdraw button greyed out.' }, { from: 'admin', text: 'This was resolved after KYC approval.' }] },
  ],
  broadcasts: [
    { title: 'Scheduled maintenance', msg: 'Jul 20, 1–2 AM UTC — brief downtime expected.', date: 'Jul 14' },
  ],
  admins: [
    { name: 'Admin', email: 'admin@agio.com', role: 'Super Admin' },
    { name: 'Nadia Rahman', email: 'nadia@agio.com', role: 'Compliance Officer' },
    { name: 'Tomasz Novak', email: 'tomasz@agio.com', role: 'Support Lead' },
  ],
  roles: [
    { name: 'Super Admin', perms: 'Full access to all modules' },
    { name: 'Compliance Officer', perms: 'KYC, Users, Reports' },
    { name: 'Support Lead', perms: 'Support Tickets, Notifications' },
  ],
  logs: [],
  settings: { reg: true, guest: true, kycreq: false, maint: false, email: true, api: true },
};

const AgioAdmin = {
  statusColor: { Active: 'text-emerald', Suspended: 'text-gold', Banned: 'text-brick', Approved: 'text-emerald', Pending: 'text-gold', Rejected: 'text-brick', Open: 'text-gold', Closed: 'text-emerald' },

  getState() {
    try {
      const raw = localStorage.getItem(AGIO_KEY);
      if (raw) return JSON.parse(raw);
    } catch (e) {}
    const seed = JSON.parse(JSON.stringify(AGIO_SEED));
    localStorage.setItem(AGIO_KEY, JSON.stringify(seed));
    return seed;
  },
  saveState(state) {
    localStorage.setItem(AGIO_KEY, JSON.stringify(state));
    this.updateBadges(state);
  },
  resetState() {
    localStorage.removeItem(AGIO_KEY);
    location.reload();
  },
  fmt(n) { return Number(n).toLocaleString(undefined, { maximumFractionDigits: 4 }); },

  toast(msg, type = 'ok') {
    const stack = document.getElementById('toastStack');
    if (!stack) return;
    const el = document.createElement('div');
    el.className = 'toast' + (type === 'err' ? ' err' : '');
    el.innerHTML = `<span>${type === 'err' ? '⚠' : '✓'}</span><span>${msg}</span>`;
    stack.appendChild(el);
    setTimeout(() => { el.style.opacity = '0'; el.style.transition = 'opacity .2s'; setTimeout(() => el.remove(), 200); }, 2400);
  },

  logAction(state, msg) {
    state.logs.unshift({ msg, time: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' }) });
    if (state.logs.length > 200) state.logs.pop();
  },

  updateBadges(state) {
    const pendingEx = state.exchanges.filter(e => e.status === 'Pending').length;
    const pendingKyc = state.kycs.filter(k => k.status === 'Pending').length;
    const openTickets = state.tickets.filter(t => t.status === 'Open').length;
    const exBadge = document.getElementById('navExchangeBadge');
    const kycBadge = document.getElementById('navKycBadge');
    const notifBadge = document.getElementById('notifBadge');
    if (exBadge) exBadge.textContent = pendingEx;
    if (kycBadge) kycBadge.textContent = pendingKyc;
    if (notifBadge) notifBadge.textContent = openTickets;
  },

  initShell() {
    const state = this.getState();
    this.updateBadges(state);
    const menuBtn = document.getElementById('menuBtn');
    const sidebar = document.getElementById('sidebar');
    const overlay = document.getElementById('overlay');
    if (menuBtn && sidebar && overlay) {
      const toggle = (open) => { sidebar.classList.toggle('open', open); overlay.classList.toggle('hidden', !open); };
      menuBtn.addEventListener('click', () => toggle(!sidebar.classList.contains('open')));
      overlay.addEventListener('click', () => toggle(false));
    }
    return state;
  },
};
