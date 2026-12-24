# Change log
This is the changelog for [Authress SDK](readme.md).

## 0.4 ##
* Add post-quantum (PQC) support. The `LoginClient` token verification verifies tokens signed with ML-DSA-44, ML-DSA-65, and ML-DSA-87 using `ext-openssl`. When the installed OpenSSL cannot load ML-DSA keys, the verifier throws `PQC_Algorithm_Not_Supported_Error`.
* `ClientAccessKey` has the new `algorithm` property, and service clients expose `verification_keys`.
* Upgrade PHP requirement to 8.4.
* [Fix] A token verification key was kept for the life of the PHP session, so a deleted key kept verifying tokens. It is now fetched again from Authress after an hour. When Authress cannot be reached the cached key is used, a key that does not exist is remembered for a minute, and at most 1000 keys are cached. Keys cached in a session by an older SDK version are not trusted.
## 0.3 ##
* Upgrade PHP requirement to 8.1.