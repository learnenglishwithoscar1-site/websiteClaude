# Learn English with Oscar website

The `site/` folder is the website. Every change to `site/` on the `main` branch
is uploaded to Tophost automatically by `.github/workflows/deploy.yml`.

## One-time setup (GitHub secrets)

In this repository open Settings > Secrets and variables > Actions and add:

| Secret | What to put in it |
| --- | --- |
| `FTP_SERVER` | FTP server name from your Tophost control panel |
| `FTP_USERNAME` | FTP username from Tophost |
| `FTP_PASSWORD` | FTP password from Tophost |
| `FTP_SERVER_DIR` | Folder on the server for this page, ending in `/` (for example `.../htdocs/learn-english/`) |
| `FTP_PROTOCOL` | Optional. `ftp` (default) or `ftps` |

Until `FTP_SERVER` and `FTP_SERVER_DIR` are set, the workflow does nothing.
Never write these values in a file or in a chat message.

## Updating the page

Ask Claude for the change. After you approve it, it is committed to `main`
and the workflow uploads it, usually within a minute or two.
