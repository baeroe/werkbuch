package protocol

import (
	"slices"
	"testing"
	"time"
)

func TestDeadline(t *testing.T) {
	started := time.Date(2026, 11, 24, 9, 0, 0, 0, time.UTC)
	given := started.Add(45 * time.Minute)

	cases := []struct {
		name string
		run  Run
		want time.Time
	}{
		{"werkbuch's deadline wins", Run{TimeoutMinutes: 120, DeadlineAt: &given}, given},
		{"start plus the limit", Run{TimeoutMinutes: 30}, started.Add(30 * time.Minute)},
		{"120 minutes without a limit", Run{}, started.Add(120 * time.Minute)},
	}
	for _, c := range cases {
		if got := c.run.Deadline(started); !got.Equal(c.want) {
			t.Errorf("%s: got %v, want %v", c.name, got, c.want)
		}
	}
}

func TestSecretsOfTheMCPServers(t *testing.T) {
	address := "https://tickets.example.com/mcp?api_key=ticket-demo-key-0815&team=a"
	r := Run{MCPServers: []MCPServer{
		{Name: "crm", Kind: "http", URL: ptr("https://crm.example.com/mcp"), Headers: []NameValue{{"Authorization", "Bearer crm-demo-key-4711"}, {"Proxy-Authorization", "Basic ZGVtbzpkZW1v"}, {"X-Team", "tools"}}},
		{Name: "ticket", Kind: "http", URL: &address},
		{Name: "files", Kind: "local", Command: ptr("npx"), Env: []NameValue{{"FILES_KEY", "files-demo-key-1337"}}},
	}}
	got := r.Secrets()
	want := []string{"Bearer crm-demo-key-4711", "crm-demo-key-4711", "Basic ZGVtbzpkZW1v", "ZGVtbzpkZW1v", "tools", address, "ticket-demo-key-0815", "a", "files-demo-key-1337"}
	slices.Sort(got)
	slices.Sort(want)
	if !slices.Equal(got, want) {
		t.Fatalf("got %v", got)
	}
	if got := (Run{Variables: []NameValue{{"SHOP_KEY", "shop-demo-key-4711"}}}).Secrets(); !slices.Equal(got, []string{"shop-demo-key-4711"}) {
		t.Fatalf("variables: got %v", got)
	}
	if got := (Run{Repositories: []Repository{{Token: "ghs_demo-token-of-a-round"}}}).Secrets(); !slices.Equal(got, []string{"ghs_demo-token-of-a-round"}) {
		t.Fatalf("repositories: got %v", got)
	}
	if (Run{}).Secrets() != nil {
		t.Fatal("no servers, no secrets")
	}
}

func ptr(s string) *string { return &s }
