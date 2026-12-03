---
name: silokit-module-configuration
description: Use when an app needs: Application and Silo runtime settings. Not yet built (skeleton).
---

1. Reach this module only through Core: `$kit->extension('configuration')`. Never import its classes.
2. It is a skeleton. Don't call anything beyond the Registry entry until its contracts exist.
3. It does not own: silokit.yaml and its production rules (Core, D31 C11).
