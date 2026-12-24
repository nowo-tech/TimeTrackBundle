# Code inventory — 017 scopes a person may hold in the device approval (2.16.0)

| Area | Files | Requirements | Tests |
| --- | --- | --- | --- |
| Port | `src/Client/ClientScopeVisibilityInterface.php`, `src/Client/AllowAllClientScopeVisibility.php`, `src/DependencyInjection/TimeTrackExtension.php` (alias, `$scopeVisibility`) | FR-SV-001 | `tests/Functional/ClientScopeVisibilityTest.php` (`testTheHostAliasReplacesTheDefault`), `tests/Unit/Client/ClientScopeVisibilityTest.php` (`testTheDefaultShowsAndGrantsEveryScope`) |
| Shown | `src/Service/DeviceAuthorizationService.php` (`visibleScopesOf()`, `approvableFamilies()`), `src/Controller/TimeTrackDeviceVerificationController.php` (`confirm()`), `src/Ui/TimeTrackPages.php` (`deviceConfirmPage()`, `scopeLabels()`) | FR-SV-002 | `ClientScopeVisibilityTest.php` (functional `testThePageHidesTheScopeAndTheApprovalDoesNotGrantIt`; unit `testAHiddenScopeIsNeitherShownNorGranted`, `testAUserWithoutAnIdSeesNothing`) |
| Granted | `src/Service/DeviceAuthorizationService.php` (`approve()`), `src/Entity/DeviceAuthorization.php` (`narrowScopes()`) | FR-SV-003, FR-SV-005 | functional `testAnApprovalWithAForgedHiddenScopeDoesNotGrantIt`; unit `testAFamilyWithNoVisibleScopeIsRefusedUnderTheLock`, `testInAMultiFamilyRequestOnlyTheHiddenFamilyIsLeftOut`, `testNarrowingNeverAddsAScope` |
| Fail closed | `src/Service/DeviceAuthorizationService.php` (`visibleScopesOf()`) | FR-SV-004 | functional `testAFailingHookGrantsNothing`; unit `testAFailingHookHidesEverythingAndLogsNeutrally` |
| Exchange | `src/Service/DeviceFamilyExchangeService.php` (`mint()`) | FR-SV-006 | functional `testTheExchangeIssuesNoHiddenScope`, `testAFailingHookMakesTheExchangeAndTheLoginIssueNothing`; `ClientScopeVisibilityDefaultTest` |
| Login | `src/Service/ClientAuthService.php` (`passwordScopes()`, `login()`), `src/Controller/TimeTrackClientApiController.php` (`login()`) | FR-SV-007 | functional `testLoginIssuesNoHiddenScope`, `testAFailingHookMakesTheExchangeAndTheLoginIssueNothing`; unit `ClientAuthServiceTest::testLoginGrantsOnlyTheVisibleScopes` |
| Shared ask | `src/Client/ClientScopeVisibilityResolver.php` | FR-SV-004, FR-SV-008 | all of the above |
| Test support | `tests/Stub/StubClientScopeVisibility.php`, `tests/Fixtures/DeviceExchange/ScopeVisibility/*`, `tests/Support/FunctionalKernel.php` (host alias) | — | — |
| Docs | `docs/USAGE.md`, `docs/SECURITY.md`, `docs/UPGRADING.md`, `docs/CHANGELOG.md` | all | — |
