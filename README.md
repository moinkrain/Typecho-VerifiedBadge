<h1 align="center">VerifiedBadge</h1>
<p align="center">
  <strong>English</strong> ·
  <a href="./README.zh-CN.md">简体中文</a>
</p>

# Introduction
VerifiedBadge is a Typecho plugin designed for user verification and identity badge management.
# Features
- Custom verification badges
- Multiple badge management
- Online verification applications
- Administrative review and approval
- User identity badge display
## Installation

1. Download the latest plugin release.
2. Extract the archive and ensure the directory is named `VerifiedBadge`.
3. Upload the directory to `usr/plugins/` in your Typecho installation.
4. Log in to the Typecho administration panel and activate VerifiedBadge from the plugin management page.

## Usage

### Badge Management

1. Navigate to Dashboard → Badge Management in the administration panel.
2. Create a badge by specifying its name, description, and icon.
3. Assign badges to individual users or multiple users in bulk.
4. Administrators can edit, delete, revoke, and designate primary badges.

### Verification Applications

1. Enable user verification applications in the plugin settings.
2. Logged-in users can access the application page at `/badge/apply`.
3. Select a badge and provide a reason for the application.
4. Administrators can approve or reject applications from the review panel.

### Badge Display

- Display verification badges alongside article authors and registered commenters.
- Display all assigned badges or only the primary badge.
- Allow users to select their primary badge and customize display preferences.

### Configuration

| Option | Default |
|---|---|
| Display Mode | All Badges |
| Verification Applications | Enabled |
| Maximum Icon Size | 512 KB |

Deactivating the plugin preserves existing badge data and uploaded icons.

## License
This project is licensed under the GNU General Public
License, version 2 or (at your option) any later version
(GPL-2.0-or-later).

See [LICENSE](./LICENSE) for details.
