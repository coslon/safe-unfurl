# Security policy

This package makes HTTP requests to addresses chosen by your users, so server-side request forgery (SSRF) is its main risk. Please report suspected vulnerabilities **privately**.

## Reporting

Use GitHub's private vulnerability reporting: open the **Security** tab of this repository and choose **Report a vulnerability**. Please do not open a public issue for a security problem.

Helpful details: the input (URL, redirect chain, DNS answers) that gets past a check, the PHP and libcurl versions, and what the request reached.

## Supported versions

Only the latest release receives security fixes.

## What the package protects against

See "Security model" in the README. Anything that lets a request reach a non-public address, bypass the pinned IP, exceed the size or time limits, or run script in a page that renders a card is in scope.
