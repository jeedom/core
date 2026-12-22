# Jeedom V4.7 Changelog

## 4.7.0

>**IMPORTANT**
>
>Back up your data before updating.\
>Jeedom 4.7 runs on Debian 11, 12, and 13. Since Debian 11 is no longer supported, we recommend upgrading to Debian 12 or 13.

### What's New

- **New login page**, with a **forgotten password** procedure: a reset link can be requested directly from the login page
- **Audit Log**: A new log records actions performed by and on users *(logins, logouts, password or API key changes, user creation and deletion, etc.)*
- **Registered devices**: Their validity period is now adjustable
- **Debian Security Updates**: These can be installed automatically from Settings → System → Configuration → OS/DB
- **Debian 13 Compatibility** *(Trixie)*
- **Background**: A retention mode allows you to reduce the number of values stored for a command *(for example, keeping only the last value of the day for an energy, gas, or water meter)*
- **Charts**: new version of the charting library, and more reliable real-time updates *(zoom level preserved, scale adjusted)*
- **Plugins**: New window for adding plugins. During a global update, plugins are no longer checked by default
- **Updates Page**: Consistent buttons and icons; update notification refreshed after each action
- **Health Page**: revised diagnostics, and an alert if the selected core version no longer exists
- **Plugin dependencies**: Jeedom waits for the system's automatic updates to finish instead of failing. An "Unlock APT" button is available in Settings → System → Configuration → OS/DB in case of a lockup
- New Jeedom logos

### What You Need to Know Before Updating

- **Text-type info widgets**: For security reasons, the HTML code they contain is no longer interpreted. A widget that previously displayed formatted text may now look different.
- **Button widgets with images**: Images must be true images, no larger than 10 MB, and must be located in Jeedom or at a web address
- **API**: User profile permissions are now enforced everywhere. API access with a restricted profile may be denied in cases where it was previously allowed.
- **Objects**: The “Display Name” setting has been removed
- **Designs**: Fixed duplicate widgets in hover and click zones. Check the position of your widgets in these zones
- **Battery**: Battery status and level messages have been updated
- **Removed**: system and package updates via Jeedom *(replaced by Debian security updates)*, sending logs to InfluxDB, and support for the nginx web server
- **Passwords**: Their storage has been strengthened. The conversion will occur automatically the next time you log in, without any action required on your part

### Corrections

- **Updates**: Jeedom always restarts after an update
- **Scenarios**: An invalid delay in a "When" block no longer causes actions to execute immediately. Fixed issues with decimal delays, the cancellation of scheduled actions, and triggers followed by a space
- **Variables and summaries**: values and notifications are updated correctly
- **Backups**: Major cloud backup services no longer fail due to lack of space, and the daily backup is no longer deleted when the maximum size is reached
- **Plugin dependencies**: No more crashes when one plugin installs another, or when the system scheduler is stopped
- **Serial ports**: Only devices that are actually present are listed
- **External Access**: The address no longer displays “http:” after enabling Jeedom DNS
- **Two-factor authentication**: The QR code appears on all set-top boxes
- **Scheduled tasks**: They are no longer ignored on certain systems
- **Startup**: Jeedom starts up correctly even if the database takes a while to become ready
- **Interface**: comprehensive icon selector with a fixed search function, language names displayed in their original languages, documentation available in your language, and apostrophes displayed correctly in messages
- **Security**: Several vulnerabilities fixed *(access to scenarios and sensitive settings, command injection, user data, PHP vulnerabilities)*
- Numerous other fixes and optimizations

>**INFORMATION**
>
>The complete list of changes, intended for developers, is available in the [release notes](https://github.com/jeedom/core/blob/master/docs/release-notes.md){:target="_blank"}.
