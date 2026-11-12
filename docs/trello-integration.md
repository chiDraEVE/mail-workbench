# Trello integration

**Languages:** English · [Deutsch](trello-integration.de.md) · [English README](../README.md)

The reporting page now reads the configured Trello board's lists and cards.
Sending selected jobs to Trello is still to be implemented. Credentials belong
in the ignored `.env` file in the repository root, never in source code or Git.

## Create an API key and token

1. Sign in to the Trello account that will own the integration.
2. Open [Trello app administration](https://trello.com/apps/admin) and create
   an app for this project. Select **My app doesn't use Power-Up capabilities**.
   This app type does not require an iframe connector URL and still supports
   API access. See Atlassian's
   [Managing Apps guide](https://developer.atlassian.com/cloud/trello/guides/power-ups/managing-apps/).
3. Open the app's API key/authentication section and generate an API key. The
   tab label can appear as **API Key** or **Trello Auth**.
4. Use the **Token** link beside the key, or open Atlassian's
   [authorization guide](https://developer.atlassian.com/cloud/trello/guides/rest-api/authorization/)
   to create a token for that key. Approve only the `read` and `write` scopes
   needed to find the target board/list and create cards. Do not request the
   `account` scope. Choose an expiration that suits your use; a new token can
   be generated if it expires.
5. Copy the key and token into the local `.env` file. Treat the token as a
   password: it grants access to Trello data and actions for the authorizing
   account. Revoke it in Trello if it is exposed.

The API key identifies the Power-Up and is not by itself sufficient to access
an account. The token grants that access and must remain private. See
[Atlassian's API introduction](https://developer.atlassian.com/cloud/trello/guides/rest-api/api-introduction/)
and [authorization reference](https://developer.atlassian.com/cloud/trello/guides/rest-api/authorization/).

## Store local settings

The repository's `.env.example` lists the settings intended for Phase 5:

```dotenv
TRELLO_API_KEY=
TRELLO_API_TOKEN=
TRELLO_BOARD_ID=
```

Copy `.env.example` to `.env` if you have not already done so, then set the
values in `.env`. Keep the example values blank and never commit your local
`.env`. Python already uses `python-dotenv` to load this file. The PHP page
uses Apache environment variables first and falls back to `.env` only when the
web-server user can read it. If `.env` stays private, add the three `TRELLO_*`
settings to the Apache virtual host with `SetEnv`, as you did for the database.
The page reads these settings and fetches the board's lists dynamically, so no
list ID needs to be stored. The board ID is configuration, not a credential.

## API overview

Trello's REST API uses the base URL `https://api.trello.com/1`. The integration
will need only a small part of it:

| Goal | Method and endpoint |
|---|---|
| List boards available to the authorized account | `GET /members/me/boards` |
| List destination lists on a board | `GET /boards/{boardId}/lists` |
| Create a card in a list | `POST /cards` with `idList`, `name` and `desc` |
| Attach the original job URL to the created card | `POST /cards/{cardId}/attachments` with `url` |
| Read cards and their attachments | `GET /lists/{listId}/cards` with `attachments=true` |

The board ID is configured in `.env`; the lists endpoint returns the list IDs
needed when creating a card. This lets the integration work with multiple
lists on that board. Creating a card returns its Trello ID and URL. The
[API introduction](https://developer.atlassian.com/cloud/trello/guides/rest-api/api-introduction/)
explains the board, list and card resources. See the official
[Boards API](https://developer.atlassian.com/cloud/trello/rest/api-group-boards/)
and [Cards API](https://developer.atlassian.com/cloud/trello/rest/api-group-cards/)
for parameters and responses.

For the classic API key/token flow, Trello accepts the key and token as request
parameters or in an OAuth authorization header. Do not print authenticated
request URLs or tokens to logs. The Phase 5 client should keep requests limited
to the selected listings and configured destination list.

## Planned project flow

The reporting page displays the configured board's lists and cards and
compares attachment URLs with normalized job publication URLs already in the
database. Cards without a URL match are marked as unmatched; they are not
imported yet. Archived lists and cards are hidden by default and can be shown
with the archive checkbox. The next step is to let you choose a job explicitly, create a Trello card from
its title and relevant details, attach its original listing URL, and record
the returned Trello card ID so the same job can be recognized later. Sending
cards and the required database changes are still to be implemented.
## Associate a card using its link

The existing-card field accepts the full card URL, for example
`https://trello.com/c/jMgjm9f6/389-software-engineer-thryve-darmstadt`.
`jMgjm9f6` is the card's Trello shortlink; `389` is its sequential board card
number, not the API card ID. The application resolves the shortlink through the
Trello API. An API card ID can still be entered directly.

## Current job workflow

The web page shows database jobs that do not yet have a Trello-card association;
it does not render the board's cards or lists as a board overview. Open lists and
board labels are loaded from Trello for the per-job forms. Archived cards are
included in the background URL match, so a job already attached to an archived
card is not queued again.

For each job, either enter an existing card ID or create a new card in a chosen
open list. Several database jobs may be associated with the same Trello card.
When associating a job with an existing card, its publication URLs are compared
with the card's attachment URLs after normalization. Missing URLs are attached;
existing attachments are left in place for manual review and cleanup.
When creating a card, the job title is used as its name, available company,
location and work mode are copied into its description, and publication URLs
are added as attachments. All labels, including `möglich`, are optional and
unselected by default. The card is created directly in the selected
list, so a Butler rule triggered by adding a card to `Stellenanzeige` should
still run. The selected label is sent explicitly as well, so the API workflow
does not rely on Butler to apply `möglich`.

On page load, attachment URLs on board cards are normalized and compared with
publication URLs in the database. A job is linked automatically only when all
matching attachments point to exactly one Trello card. If multiple cards match,
the page leaves the job unassigned for a deliberate manual choice. Automatic
matching is based on listing URLs; title/company or description similarity is
not yet used to merge database jobs.

Apply migration `database/migrations/004_job_trello_cards.sql` once to an
existing database before using the association workflow. The same table is
included in `database/schema.sql` for fresh installations.
