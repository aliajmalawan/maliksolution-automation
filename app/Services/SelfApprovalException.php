<?php
namespace App\Services;

/** Thrown when somebody tries to approve something they wrote or submitted themselves (four-eyes rule). Answered with HTTP 403. */
class SelfApprovalException extends \InvalidArgumentException {}
