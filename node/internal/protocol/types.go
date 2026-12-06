// Package protocol defines the JSON messages exchanged between the node agent
// and the Ashlab control plane (agent API v1). The Laravel control plane
// (Phase 3) implements the server side of these types; see docs/agent-protocol.md.
package protocol

// EnrollRequest is sent once, authenticated with a one-time enrollment token.
type EnrollRequest struct {
	CSRPEM       string `json:"csr_pem"`
	WGPublicKey  string `json:"wg_public_key"`
	AgentVersion string `json:"agent_version"`
	Hostname     string `json:"hostname"`
}

// EnrollResponse carries the node's identity and static network settings.
type EnrollResponse struct {
	ServerID       string `json:"server_id"`
	CertificatePEM string `json:"certificate_pem"`
	// ClientCAPEM is the CA that issued CertificatePEM (kept for renewal checks).
	ClientCAPEM string          `json:"client_ca_pem"`
	WireGuard   WireGuardConfig `json:"wireguard"`
}

// WireGuardConfig is the node-side interface configuration.
type WireGuardConfig struct {
	// Address is the gateway address with prefix, e.g. "10.8.0.1/16".
	Address    string `json:"address"`
	ListenPort int    `json:"listen_port"`
	MTU        int    `json:"mtu,omitempty"`
}

// RenewRequest asks for a new client certificate (sent over mTLS).
type RenewRequest struct {
	CSRPEM string `json:"csr_pem"`
}

// RenewResponse returns the renewed certificate.
type RenewResponse struct {
	CertificatePEM string `json:"certificate_pem"`
}

// DesiredState is the complete state a node must converge to.
// It is always a full snapshot; Revision increases monotonically.
type DesiredState struct {
	Revision int64      `json:"revision"`
	Peers    []Peer     `json:"peers"`
	Proxy    ProxyState `json:"proxy"`
}

// Peer is one client device allowed on this node.
type Peer struct {
	PublicKey  string   `json:"public_key"`
	AllowedIPs []string `json:"allowed_ips"`
}

// ProxyState configures the browser proxy gateway on the node.
type ProxyState struct {
	Enabled bool `json:"enabled"`
	// VerifyKeys are hex-encoded Ed25519 (PASETO v4.public) public keys.
	// More than one is present during key rotation.
	VerifyKeys       []string         `json:"verify_keys"`
	RevokedJTIs      []string         `json:"revoked_jtis"`
	RevokedSubjects  []RevokedSubject `json:"revoked_subjects"`
	MaxConnsPerToken int              `json:"max_conns_per_token,omitempty"`
	// Blocklists are the Threat Protection lists the node should hold. The
	// agent downloads each version from the control plane (GET /blocklists/{category}).
	Blocklists []Blocklist `json:"blocklists,omitempty"`
	// RelaySources are the public IPv4 addresses of Double VPN entry nodes
	// allowed to present relay tokens to this (exit) node.
	RelaySources []string `json:"relay_sources,omitempty"`
}

// Blocklist identifies one compiled category list. Version is the lowercase
// hex SHA-256 of the file content, so the agent can verify the download.
type Blocklist struct {
	Category string `json:"category"`
	Version  string `json:"version"`
	Entries  int    `json:"entries"`
}

// RevokedSubject invalidates every token for Subject issued before Before (unix seconds).
type RevokedSubject struct {
	Subject string `json:"sub"`
	Before  int64  `json:"before"`
}

// Heartbeat is posted periodically. It deliberately contains no destination,
// DNS, or source-IP information.
type Heartbeat struct {
	AgentVersion    string            `json:"agent_version"`
	RevisionApplied int64             `json:"revision_applied"`
	UptimeSeconds   int64             `json:"uptime_seconds"`
	CPUPercent      float64           `json:"cpu_percent"`
	MemoryPercent   float64           `json:"memory_percent"`
	Load1           float64           `json:"load1"`
	PeersTotal      int               `json:"peers_total"`
	PeersActive     int               `json:"peers_active"`
	RxBytes         uint64            `json:"rx_bytes"`
	TxBytes         uint64            `json:"tx_bytes"`
	PeerCounters    []PeerCounter     `json:"peer_counters"`
	ProxyUsage      *ProxyUsage       `json:"proxy_usage,omitempty"`
	Services        map[string]string `json:"services"`
	CertNotAfter    int64             `json:"cert_not_after"`
}

// PeerCounter holds cumulative counters for one peer since it was added.
type PeerCounter struct {
	PublicKey         string `json:"public_key"`
	RxBytes           int64  `json:"rx_bytes"`
	TxBytes           int64  `json:"tx_bytes"`
	LastHandshakeUnix int64  `json:"last_handshake_unix"`
}

// ProxyUsage is reported by the proxy gateway: cumulative counters per token
// subject since the gateway process started (identified by BootID).
type ProxyUsage struct {
	BootID   string              `json:"boot_id"`
	Counters []ProxySubjectUsage `json:"counters"`
	// Blocked is the number of requests refused by Threat Protection since start.
	Blocked int64 `json:"blocked,omitempty"`
}

// ProxySubjectUsage is the cumulative traffic of one token subject (device).
type ProxySubjectUsage struct {
	Subject string `json:"sub"`
	RxBytes int64  `json:"rx_bytes"`
	TxBytes int64  `json:"tx_bytes"`
}
