MEMS CONSISTENT BLUE UI + PROFILE PHOTOS

This build was applied directly to the uploaded MEMS_Visual_Dashboard_Redesign project.

WHAT CHANGED
1. Shared visual theme
   - White + blue visual language across PHP pages
   - Consistent navy text, blue accents, rounded cards, light borders and shadows
   - Sidebar converted to the same white/blue navigation style
   - Existing tablet/mobile sidebar behaviour preserved

2. Manage Leaves
   - Rebuilt to closely match the approved mock-up:
     hero header, 4 KPI cards, leave calendar, department summary,
     tabbed leave applications, search/filter, employee profile photos,
     status pills and Review action.
   - Responsive layout becomes stacked on smaller screens.

3. Employee profile photos
   - Every employee can upload/replace their own photo from My Profile.
   - JPG / PNG / WEBP only.
   - Maximum 15 MB.
   - Stored under uploads/profiles/.
   - Photos appear in Manage Leaves and sidebar profile card.
   - Fallback initials remain when no photo exists.

DATABASE
The supplied project schema already contains users.profile_photo.
If your LIVE database does not contain it, run:
  mems_profile_photo_update.sql

No other SQL change is required.

IMPORTANT
After replacing the project:
- Ctrl + F5
- Test Profile -> Choose Photo
- Test HOD/Manager/HR -> Manage Leaves
- Test tablet and phone responsive layout
