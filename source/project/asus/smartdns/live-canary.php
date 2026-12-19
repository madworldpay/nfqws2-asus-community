<?php
/** Prove which managed resolver answered using the packaged DNS probe. */
final class AsusSmartDnsLiveCanary
{
    private string $name;
    private string $answer;

    public function __construct(string $requestId,private int $port)
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$requestId) || !in_array($port,[6054,6055],true)) {
            throw new RuntimeException('invalid_dns_probe');
        }
        $this->name='nfqws2-'.$requestId.'.invalid';
        // ASUS dnsmasq can filter documentation ranges under rebind protection.
        // These are runtime-only A records for random .invalid names; no connection
        // is made to either address. The distinct values identify the listener.
        $this->answer=$port===6054?'1.1.1.1':'1.0.0.1';
    }

    /** Runtime-only record. The user's profile and its hash do not include it. */
    public function directive(): string
    {
        return 'address /'.$this->name.'/'.$this->answer;
    }

    /** The caller runs the verified native probe and decodes its bounded JSON. */
    public function verify(int $listener,callable $query): bool
    {
        if ($listener!==53 && $listener!==$this->port) return false;
        foreach (['udp','tcp'] as $protocol) {
            try {
                $reply=$query(['127.0.0.1',(string)$listener,$this->name,'A',$protocol,'450']);
            } catch (Throwable $error) {return false;}
            if (!is_array($reply) || ($reply['ok']??null)!==true || ($reply['rcode']??null)!==0
                || ($reply['truncated']??null)!==false || ($reply['answers']??null)!==[$this->answer]) {
                return false;
            }
        }
        return true;
    }
}
