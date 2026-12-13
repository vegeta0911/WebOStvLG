<?php
class WebOStvLG_Ping {

    public function ping($method = 'addr') {

        // Adresse IP uniquement, jamais interpretee par le shell. -W 2 : 2 s max par paquet.
        if ($method != '' && filter_var($method, FILTER_VALIDATE_IP)) {
            $exec_string = 'sudo ping -c 2 -W 2 ' . escapeshellarg($method) . ' 2> /dev/null';
            exec($exec_string, $output, $return);
            return $return;
        }
        return false;

    }
}
?>
