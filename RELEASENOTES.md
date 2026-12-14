First release of the New Line Web Design fork. It continues from Akeeba Panopticon 2.6.0, which was the last release of the original project.

* **Updates come from this repository.** The built-in updater now checks the releases of `newlinewebdesign/panopticon` instead of the original project.
* **Add-ons included.** The J2Commerce Audit page, the site backup endpoints and the onboarding template are now part of the package.
* **Add-ons fixed for 2.6.0.** They use the new permission checks, and the audit page handles connection failures the way the new HTTP library reports them.

Coming from 2.5.0 or earlier, this update also includes everything in [2.6.0](https://github.com/getpanopticon/panopticon/releases/tag/2.6.0), which fixes critical security issues. Review your users' access after updating: 2.6.0 converts users and groups to new permissions.
