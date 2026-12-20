# Security Policy

**PLEASE DON'T DISCLOSE SECURITY-RELATED ISSUES PUBLICLY, [SEE BELOW](#reporting-a-vulnerability).**

## Supported Versions

| Version | Supported |
|---|---|
| 3.1.x | :white_check_mark: |
| 3.0.x | :x: update to 3.1 (3.0.2 has the security fixes of its time) |
| 2.0.x | Security fixes only |
| < 2.0 | :x: |

Security releases:

- **3.1.1:** methods of a model could be called through relation sorting from the request. Only 3.1.0 is affected, 3.0.x and 2.x are not.
- **3.0.2 / 2.0.4** and **3.0.1 / 2.0.3:** link rendering and sorting fixes, update to these versions or later.

## Reporting a Vulnerability

If you discover any security related issues, please email security@akaunting.com instead of the issue tracker.
