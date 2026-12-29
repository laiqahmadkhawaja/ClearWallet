# Template Update Guide: Auto `versionCode` Bump on Native Android Changes

This guide explains how to update the template repository's `.github/workflows/build.yml` so `versionCode` automatically increments **only when `android/` files change**—triggering an automatic APK OTA update for users without forcing full APK downloads on PHP/JS/CSS-only updates.

## How It Works
1. **Web-only push** (`*.php`, `assets/*`, etc.): `android/` is unchanged, so `versionCode` stays equal to the currently published `latest` release's `versionCode`. The app only downloads `www-update.zip`.
2. **Native Android push** (`android/` files modified): CI compares `android/app/build.gradle` against the live `latest/version.json` and auto-bumps `versionCode` to `published + 1` in both the compiled APK and `version.json` (without creating extra CI commits).
3. **Manual bump**: If you already bumped `versionCode` in `android/app/build.gradle` above the published `versionCode`, CI respects your value without double-bumping.

## Changes to `.github/workflows/build.yml`

### 1. Set `fetch-depth: 2` on Checkout
```yaml
      - name: Checkout repository
        uses: actions/checkout@v4
        with:
          fetch-depth: 2
```

### 2. Add the `Resolve Android versionCode` step before packaging `assets/www`
```yaml
      - name: Resolve Android versionCode (Auto-Bump on android/ Changes)
        run: |
          GRADLE_VER=$(grep -oE 'versionCode [0-9]+' android/app/build.gradle | head -n1 | awk '{print $2}')
          GRADLE_VER=${GRADLE_VER:-1}

          PUBLISHED_VER=$(curl -fsSL "https://github.com/${GITHUB_REPOSITORY}/releases/download/latest/version.json" 2>/dev/null | grep -oE '"versionCode"\s*:\s*[0-9]+' | grep -oE '[0-9]+' || echo "0")
          PUBLISHED_VER=${PUBLISHED_VER:-0}

          ANDROID_CHANGED=""
          if git rev-parse --verify HEAD~1 >/dev/null 2>&1; then
            ANDROID_CHANGED=$(git diff --name-only HEAD~1 HEAD -- android/ || true)
          fi

          FINAL_VER=$GRADLE_VER
          if [ "$PUBLISHED_VER" -gt "$FINAL_VER" ]; then
            FINAL_VER=$PUBLISHED_VER
          fi

          if [ -n "$ANDROID_CHANGED" ] && [ "$GRADLE_VER" -le "$PUBLISHED_VER" ]; then
            FINAL_VER=$((PUBLISHED_VER + 1))
            echo "Native android/ change detected: auto-bumping versionCode $PUBLISHED_VER -> $FINAL_VER"
          else
            echo "Using versionCode=$FINAL_VER (published=$PUBLISHED_VER, gradle=$GRADLE_VER)"
          fi

          sed -i -E "s/versionCode [0-9]+/versionCode ${FINAL_VER}/" android/app/build.gradle
```

*(Keep the existing `Package ...` step right after this — it reads `versionCode` from `android/app/build.gradle` into `version.json`.)*
