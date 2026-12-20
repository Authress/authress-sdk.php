<?php
namespace AuthressSdk\Login;

/**
 * The token was signed with a post-quantum algorithm (ML-DSA) that this runtime cannot verify, so the user must be treated as unauthorized.
 * PHP verifies ML-DSA only through the OpenSSL extension, which needs PHP 8.4 or later built against OpenSSL 3.5 or later, and no audited pure-PHP ML-DSA exists.
 */
class PQC_Algorithm_Not_Supported_Error extends UnsupportedAlgorithmException
{
}
