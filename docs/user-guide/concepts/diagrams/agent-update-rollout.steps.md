1. **You:** Publish a release: ring and rollout percent (a minimum version can be set only on a manual release) → go to step 2.
2. **Agent:** Device checks in and RivetIT works out what it may be offered → go to step 3.
3. **RivetIT:** Agent updates switch is on, and a hosted release has an https Service URL? → yes: go to step 4; no: go to step 9.
4. **RivetIT:** Ring: pilot device sees pilot and stable releases, stable device only stable → eligible: go to step 5; no: go to step 9.
5. **RivetIT:** Same operating system and architecture, and release is active? → yes: go to step 6; no: go to step 9.
6. **RivetIT:** Newer than the running version, and running version at least the minimum? → yes: go to step 7; no: go to step 9.
7. **RivetIT:** This device has not reported this version as failed? → yes: go to step 8; no: go to step 9.
8. **RivetIT:** Bucket crc32(device id | version) mod 100 is below the rollout percent? → yes: go to step 10; no: go to step 9.
9. **RivetIT:** Nothing offered this time; the device stays on its version
10. **RivetIT:** Highest passing version wins; reply carries a signed update offer → go to step 11.
11. **RivetIT:** Manifest signed with the instance key over the package checksum (security check) → go to step 12.
12. **Agent:** Downloads from an allowed https host, checks size, checksum and signature, test-starts the new file (security check) → go to step 13.
13. **Agent:** Rolls back if the new version does not check in within the probation time; next check-in reports ok, failed or rolled back
