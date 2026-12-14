# Stand-in for akeeba/buildfiles

`tests/browser` and `tests/Installation` use Akeeba's shared Playwright tools, expected in `../buildfiles`. That
repository is private, so this folder provides the few functions the tests need:

    cp -r .github/ci/buildfiles ../buildfiles && npm ci --prefix ../buildfiles
