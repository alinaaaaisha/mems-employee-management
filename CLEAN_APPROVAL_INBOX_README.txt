MEMS CLEAN APPROVAL INBOX

This version removes the Notification Center and redesigns Manage Leaves
into a focused Approval Inbox for HOD / Manager / HR.

WHAT CHANGED
- Notification Center removed from sidebar and project
- Manage Leaves no longer uses large KPI cards or an overcrowded table
- Status tabs: Pending, Endorsed, Approved, Rejected, All
- One simple search field + leave type filter
- Compact employee request cards
- One clear action: Review
- Approve / Endorse / Reject remain inside leave_review.php
- Leave Calendar remains a separate page
- Pending badges in the sidebar remain
- Memo Analytics remains for Admin/HR
- Existing backend approval authority/workflow is preserved

DESIGN LOGIC
Manage Leaves = Approval Inbox
Leave Calendar = Planning
Leave Review = Decision

NO SQL CHANGES REQUIRED.

TEST
HOD / Manager / Admin-HR:
Dashboard -> Manage Leaves -> Pending -> Review -> Endorse/Approve/Reject

Staff dashboard and staff leave pages were not redesigned.
