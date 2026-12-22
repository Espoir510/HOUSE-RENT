# Haven & Key

PHP/MySQL rental management application for XAMPP.

## Set up locally

1. Copy the project folder to `C:\xampp\htdocs\house-rent`.
2. Start **Apache** and **MySQL** in the XAMPP Control Panel.
3. Open phpMyAdmin at `http://localhost/phpmyadmin`.
4. Import `database/schema.sql`. It creates the `haven_key` database and required tables.
5. Visit `http://localhost/house-rent/`. The first visit redirects to secure Super Admin setup. Create the first account; there are no default credentials.

The local database defaults in `includes/bootstrap.php` match a standard XAMPP install (`127.0.0.1:3306`, database `haven_key`, user `root`, blank password). If your MySQL root account has a password or a nonstandard port, set `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASSWORD` in the Apache environment before starting Apache. Do not commit production database credentials.

After creating the Super Admin, use **User Management** to create or approve landlord accounts. Active landlords add properties from their landlord portal and manage maintenance requests assigned to their leases. Staff can edit listings and manage applications; only Super Admins can manage accounts and billing.

For an existing installation, import `database/schema.sql` again after updating the app. Its repeatable migrations add the currency, property/lease contract, notification, maintenance-routing, and saved rental-option tables; approved applications also reserve their listings.

## Stored workflows

- Public rental listings and search filters read available property records from MySQL, with property-type, rent-range, and bedroom filters. Approved applications reserve the property in a transaction, removing it from public search and preventing duplicate approvals until staff creates the tenancy or releases the approval. Public cards, property details, and landlord/admin listing views show every saved gallery photo in responsive grids, along with map coordinates on property details.
- Rental search and property details display saved latitude/longitude coordinates on Leaflet/OpenStreetMap maps. Enter coordinates when creating or editing a property; addresses are not geocoded automatically.
- Rental applications, private application documents, landlord enquiries, contact messages, and maintenance requests are stored in the database.
- Landlord property submissions, staff listing edits, application decisions, landlord maintenance status changes, invoice creation, manual payment records, reminders, and account suspension/archive are database-backed. Admin account deletion archives access and preserves linked property, lease, and billing history.
- Landlords can review applications for their own properties; approving one reserves that property so it no longer appears in Find a Home. Staff can release an approved application when the tenancy will not proceed; the property returns to search only if no other approval or active lease remains. The landlord workspace does not expose applicant document downloads. Landlords can edit their own listings, add up to five property photos at a time from each property card, use browser location permission to fill map coordinates, and add free or priced services. Property types entered through “Other,” employment statuses entered through “Other,” and tenant income sources entered through “Other” are saved as reusable options. The long property form is collapsed until requested. Removing a property permanently deletes it only when it has no linked lease, application, or maintenance records; otherwise the listing is hidden to preserve history. Staff and Super Admins can edit property details and services.
- Landlords can upload a reusable private PDF lease-contract template directly from each property card, including before a tenancy exists. New leases inherit that template; active leases without a contract receive it when uploaded. Individual active-tenancy contracts can also be uploaded or replaced in the landlord workspace’s Lease contracts section. Existing lease-specific contracts are preserved when a template is replaced. Tenants can open, print, or download their lease contract, and rent submissions remain disabled until one is available. Contract files are stored under `storage/private` and served only to the lease’s tenant/landlord or staff.
- File inputs show when a selected document or photo is ready to upload; files are stored only after the user submits the relevant form. Logout asks for confirmation in the role workspaces.
- Signed-in tenants, landlords, staff, and Super Admins have a notification inbox with unread counts, read controls, sender-name/role snapshots, and timestamps. Workflow updates cover landlord registration, applications, maintenance, leases/contracts, tenant payment review, account status/password changes, and landlord billing actions. Staff/Super Admins can send announcements to all active users, a role, or selected users; landlords can message only tenants on their active leases. These are in-app notifications; queued email/SMS delivery still requires a provider.
- Tenants must sign in and select an active lease to submit maintenance requests. Requests are routed to that lease’s landlord, who manages status from the landlord portal. Maintenance is not shown in Admin; requests without a linked active lease cannot be submitted.
- Landlords enter rent in a selected source currency and choose a display currency for estimates. The app caches daily USD-base rates from [ExchangeRate-API](https://www.exchangerate-api.com), displays the estimate timestamp/cache state, and links to the rate provider for attribution. If rates are unavailable, the original price remains visible and the estimate is marked unavailable. Enable PHP cURL and outbound HTTPS for automatic refresh; the app retains its cached rates if a refresh fails.
- Staff can create an active tenancy for a registered tenant and an available or application-reserved property. The listing changes to rented when the tenancy is created. Tenants then submit M-Pesa or bank-transfer references from **My account**; rent balances only update after staff confirmation.
- Registration offers tenant, landlord, and admin account types. Tenants can sign up immediately; landlord accounts require Super Admin approval; public admin registration is limited to the initial setup.
- User passwords are hashed, forms use session-bound CSRF tokens, and application files are stored outside the public web root. Archived accounts retain their linked historical records.

Email/SMS reminders are recorded in a delivery queue but need a configured provider/worker to actually send. Tenant payments are manually verified; online gateway processing needs an external integration. Map tiles require an internet connection and are provided by OpenStreetMap; follow its tile usage policy for production traffic.
