<?php
declare(strict_types=1);

namespace CertMock;

use CertMock\Pki\CertificateAuthority;

/** 1 リクエストの処理に使う部品をまとめたもの。 */
final class Services
{
    public Db $db;
    public Operation $operation;
    public Settings $settings;
    public Log $log;
    public CertificateAuthority $ca;
    public Orders $orders;

    public function __construct(Operation $operation)
    {
        $this->db = Db::open();
        $this->operation = $operation;
        $this->settings = new Settings($this->db);
        $this->log = new Log($this->db, $this->settings);
        $this->ca = new CertificateAuthority($this->db);
        $this->orders = new Orders($this->db, $this->settings, $this->log, $operation, $this->ca);
    }
}
