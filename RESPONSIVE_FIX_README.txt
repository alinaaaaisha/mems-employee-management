MEMS RESPONSIVE MOBILE FIXED VERSION

This version is rebuilt from MEMS_Clean_Approval_Inbox and fixes the mobile layout.

CHANGES
- True off-canvas sidebar for tablet/mobile
- Hamburger is fixed at top-left and does not sit inside Quick Actions
- Sidebar slides over content, not beside it
- Overlay + X + Escape close behavior
- Main content becomes full-width below 1024px
- Management Dashboard Quick Actions become 2 columns on phone
- Dashboard grids collapse cleanly
- Cards cannot force desktop width
- Tables can scroll horizontally where necessary
- Quick Actions are moved lower in the management dashboard rather than appearing above the greeting

BREAKPOINTS
Desktop: >1024px
Tablet: <=1024px
Phone: <=600px

NO SQL CHANGES REQUIRED.

After replacing the project:
1. Restart/refresh Apache if needed.
2. Open management_dashboard.php
3. Press Ctrl+F5.
4. Test Chrome DevTools at iPhone SE 375x667.
