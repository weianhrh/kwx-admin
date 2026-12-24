<?php
if (!defined('KWX_JOINT_REVIEW')) {http_response_code(403);exit;}
return new mysqli('localhost','kwx_review_only','be1c71ab596b45e246503513bd99795c9d6b8ffd03902506b975b6cf0160395f','5grc',3306,'/tmp/mysql.sock');
