---
name: check-upstream
description: Checks open upstream issues in thesis-php/thesis when asked to see which workarounds can be removed or simplified.
---

# Check upstream

List all open issues with the `upstream` label. The GitHub issues endpoint also returns pull requests.

```sh
gh api --paginate 'repos/thesis-php/thesis/issues?state=open&labels=upstream&per_page=100' \
  --jq '.[] | select(.pull_request == null) | [.html_url, .title, .body]'
```

If the list is empty, say so and stop. Report access failures separately.

For each issue:

1. Read the discussion and check that the workaround still exists in the checkout.
   If it is gone, check the default branch before suggesting closure.
2. Follow the external links. Check why the issue closed, which change fixed it and which
   release includes that change. A merged PR alone does not establish that a fix shipped.
   Without a linked issue, use release notes and the reproduction in the Thesis issue.
3. Compare the fixed version with the versions we use. For dev tools check `composer.lock`
   and the installed version. For package users check the lowest versions allowed by
   `package.php`. For runtime and CI changes check Docker images, extensions and runners.
4. Check the issue's acceptance criteria. Prefer a focused reproduction on the affected
   platform. If you cannot verify a condition, say what remains to be tested.

Report actionable issues first. Link each Thesis issue and the evidence, give the relevant
versions and recommend the next step. Separate changes we can make now from those that
need an upgrade, an upstream release or further investigation.

By default, report only. Leave the checkout, issues and subscriptions unchanged.
