package mcpconfig

import (
	"encoding/json"
	"os"
	"slices"
	"testing"

	"github.com/baeroe/werkbuch/runner/internal/protocol"
)

func TestWrite(t *testing.T) {
	var r protocol.Run
	r.Werkbuch.MCPURL, r.Werkbuch.Token = "https://werkbuch.example.com/mcp", "tok"
	f, err := Write(r)
	if err != nil {
		t.Fatal(err)
	}
	dir, _ := os.Stat(f.Dir)
	file, _ := os.Stat(f.Path)
	if dir.Mode().Perm() != 0o700 || file.Mode().Perm() != 0o600 {
		t.Fatalf("modes %v %v", dir.Mode(), file.Mode())
	}
	var body struct {
		MCPServers map[string]struct {
			Type    string            `json:"type"`
			URL     string            `json:"url"`
			Headers map[string]string `json:"headers"`
		} `json:"mcpServers"`
	}
	data, _ := os.ReadFile(f.Path)
	json.Unmarshal(data, &body)
	s := body.MCPServers["werkbuch-run"]
	if s.Type != "http" || s.URL != r.Werkbuch.MCPURL || s.Headers["Authorization"] != "Bearer tok" || len(body.MCPServers) != 1 {
		t.Fatalf("%s", data)
	}
	prompt, err := f.Put("system-prompt.md", "contract")
	if info, _ := os.Stat(prompt); err != nil || info.Mode().Perm() != 0o600 {
		t.Fatalf("prompt %v", err)
	}
	f.Remove()
	if _, err := os.Stat(f.Dir); !os.IsNotExist(err) {
		t.Fatal("not removed")
	}
}

func TestWriteTheServersOfTheOrganization(t *testing.T) {
	var r protocol.Run
	r.Werkbuch.MCPURL, r.Werkbuch.Token = "https://werkbuch.example.com/mcp", "tok"
	crm, wiki, npx := "https://crm.example.com/mcp", "http://wiki.example.com/mcp?key=wiki-demo-key-2342", "npx"
	r.MCPServers = []protocol.MCPServer{
		{Name: "crm", Kind: "http", URL: &crm, Headers: []protocol.NameValue{{Name: "Authorization", Value: "Bearer crm-demo-key-4711"}}},
		{Name: "wiki", Kind: "http", URL: &wiki},
		{Name: "files", Kind: "local", Command: &npx, Args: []string{"files-mcp@1.0.0"}},
	}
	f, err := Write(r)
	if err != nil {
		t.Fatal(err)
	}
	defer f.Remove()
	var body struct {
		MCPServers map[string]struct {
			Type    string            `json:"type"`
			URL     string            `json:"url"`
			Headers map[string]string `json:"headers"`
		} `json:"mcpServers"`
	}
	data, _ := os.ReadFile(f.Path)
	json.Unmarshal(data, &body)
	if s := body.MCPServers["crm"]; s.Type != "http" || s.URL != crm || s.Headers["Authorization"] != "Bearer crm-demo-key-4711" {
		t.Fatalf("%s", data)
	}
	if s := body.MCPServers["wiki"]; s.URL != wiki || s.Headers == nil || len(s.Headers) != 0 {
		t.Fatalf("%s", data)
	}
	// local servers come with WEBU-133
	if _, ok := body.MCPServers["files"]; ok || len(body.MCPServers) != 3 || !slices.Equal(f.Servers, []string{"crm", "wiki"}) {
		t.Fatalf("%s %v", data, f.Servers)
	}
}
