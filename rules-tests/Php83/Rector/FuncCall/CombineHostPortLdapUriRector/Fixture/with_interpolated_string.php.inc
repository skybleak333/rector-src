<?php

namespace Rector\Tests\Php83\Rector\FuncCall\CombineHostPortLdapUriRector\Fixture;

class WithInterpolatedString
{
    public function run($scheme, $host, $port)
    {
        $ldapconn = ldap_connect("ldap://$host", $port);
        $ldapconn = ldap_connect("{$scheme}://{$host}", $this->port);
    }
}

?>
-----
<?php

namespace Rector\Tests\Php83\Rector\FuncCall\CombineHostPortLdapUriRector\Fixture;

class WithInterpolatedString
{
    public function run($scheme, $host, $port)
    {
        $ldapconn = ldap_connect("ldap://$host" . ':' . $port);
        $ldapconn = ldap_connect("{$scheme}://{$host}" . ':' . $this->port);
    }
}

?>
