package codex

import (
	"context"
	"io"
	"os"
	"slices"
	"strings"
	"testing"

	"github.com/baeroe/werkbuch/runner/internal/adapters"
	"github.com/baeroe/werkbuch/runner/internal/mcpconfig"
	"github.com/baeroe/werkbuch/runner/internal/protocol"
)

func TestArgsAndPrompt(t *testing.T) {
	var r protocol.Run
	r.Type, r.Light, r.Model, r.Prompt, r.SystemPrompt = "comment", true, "gpt-5-codex", "answer", "contract"
	r.Werkbuch.MCPURL, r.Werkbuch.Token = "https://werkbuch.example.com/mcp", "01abc|wb_secretsecretsecretsecretsecret"
	sess := "th-1"
	r.Thread = &protocol.Thread{ID: "t", SessionID: &sess}
	// a dot in the path, as under `~/.local/share/werkbuch-runner`: Codex 0.179.0 splits a key of `-c` at it, quoted or not
	j := adapters.Job{Run: r, Binary: "/bin/codex", Dir: "/h/.local/w", TokenEnv: "WERKBUCH_RUN_TOKEN"}
	args := Args(j)
	joined := strings.Join(args, " ")
	if !strings.Contains(joined, "-m gpt-5-codex") || !strings.Contains(joined, `bearer_token_env_var="WERKBUCH_RUN_TOKEN"`) || !strings.HasSuffix(joined, "resume th-1 -") {
		t.Fatalf("args %v", args)
	}
	if !strings.Contains(joined, "--sandbox read-only") || strings.Contains(joined, "dangerously") {
		t.Fatalf("a comment runs read-only: %v", args)
	}
	if !slices.Contains(args, `projects={"/h/.local/w"={trust_level="untrusted"}}`) {
		t.Fatalf("the working folder stays untrusted: %v", args)
	}
	if strings.Contains(joined, "permissions") {
		t.Fatalf("only a round has the profile: %v", args)
	}
	r.Type = protocol.Manage
	round := strings.Join(Args(adapters.Job{Run: r, TokenEnv: "T", Dir: "/w", Private: "/p"}), " ")
	home, _ := os.UserHomeDir()
	profile := `permissions.werkbuch-round={filesystem={"/"="read",` + toml(home) + `="none",` + toml(strings.TrimRight(os.TempDir(), "/")) + `="none"`
	if strings.Contains(round, "--sandbox") || !strings.Contains(round, profile) || !strings.Contains(round, `"/w"="read","/p"="read"}} -c default_permissions="werkbuch-round"`) {
		t.Fatalf("a round hides the home and temporary folder but its checkouts and private folder, in the profile alone: %v", round)
	}
	r.Type = "comment"
	// the field decides, not the kind (WEBU-115): the same comment without `light` writes
	r.Light = false
	if task := strings.Join(Args(adapters.Job{Run: r, TokenEnv: "T", Dir: "/w"}), " "); !strings.Contains(task, "dangerously-bypass") || strings.Contains(task, "read-only") || strings.Contains(task, "untrusted") {
		t.Fatalf("task %v", task)
	}
	r.Light = true
	if strings.Contains(joined, "secret") {
		t.Fatal("token in the arguments")
	}
	cmd := Adapter{}.Command(j)
	in, _ := io.ReadAll(cmd.Stdin)
	if !strings.HasPrefix(string(in), "contract") || !strings.HasSuffix(string(in), "answer") {
		t.Fatalf("prompt %q", in)
	}
	r.SystemPrompt = ""
	if Prompt(r) != "answer" {
		t.Fatal("plain prompt")
	}
}

const sample = `{"type":"thread.started","thread_id":"th-9"}
{"type":"item.completed","item":{"type":"command_execution","command":"go test ./...","exit_code":1}}
{"type":"item.completed","item":{"type":"mcp_tool_call","server":"skilltri","tool":"werkbuch_manage-work-items"}}
{"type":"item.completed","item":{"type":"file_change","changes":[{"path":"a.go"}]}}
{"type":"item.completed","item":{"type":"agent_message","text":"Verdict: approve"}}
{"type":"turn.completed","usage":{"input_tokens":3,"cached_input_tokens":2,"output_tokens":4}}
garbage
{"type":"turn.completed","usage":{"input_tokens":7,"cached_input_tokens":5,"cache_write_input_tokens":1,"output_tokens":6}}`

func TestCachedTokensCountOnce(t *testing.T) {
	s := Adapter{}.Stream()
	s.Feed([]byte(`{"type":"turn.completed","usage":{"input_tokens":3,"cached_input_tokens":2,"output_tokens":4}}`))
	if u := *s.Outcome().Usage; u != (protocol.Usage{Input: 3, Output: 4, CacheRead: 2}) {
		t.Fatalf("usage %+v", u)
	}
}

func TestStream(t *testing.T) {
	s := Adapter{}.Stream()
	var kinds []string
	for _, l := range strings.Split(sample, "\n") {
		for _, e := range s.Feed([]byte(l)) {
			kinds = append(kinds, e.Kind)
		}
	}
	if !slices.Equal(kinds, []string{"system", "tool", "tool", "tool", "text", "result", "system", "result"}) {
		t.Fatalf("kinds %v", kinds)
	}
	// a second turn reports the total of the thread again: it replaces the first, nothing is summed
	if u := *s.Outcome().Usage; u != (protocol.Usage{Input: 7, Output: 6, CacheRead: 5, CacheWrite: 1}) {
		t.Fatalf("usage %+v", u)
	}
	o := s.Outcome()
	if o.SessionID != "th-9" || o.Answer != "Verdict: approve" || !slices.Equal(o.Werkbuch, []string{"skilltri"}) {
		t.Fatalf("%+v", o)
	}
	s.Feed([]byte(`{"type":"turn.failed","error":{"message":"model not found"}}`))
	if o := s.Outcome(); !o.IsError || o.Error != "model not found" {
		t.Fatalf("%+v", o)
	}
}

func TestCodexCannotBeSteered(t *testing.T) {
	// `codex exec` reads its prompt once: werkbuch makes a correction of the comments after the run (WEBU-95)
	if _, ok := adapters.For("codex").(adapters.Steering); ok {
		t.Fatal("codex claims it can be steered")
	}
}

func TestMCPServersOfTheOrganizationTakeTheirValuesFromTheEnvironment(t *testing.T) {
	var r protocol.Run
	r.Type, r.Light = "review", true
	j := adapters.Job{Run: r, Dir: "/w", MCPEntries: []mcpconfig.Entry{
		{Name: "crm", URL: "https://crm.example.com/mcp", Headers: []protocol.NameValue{{Name: "Authorization", Value: "Bearer crm-demo-key-4711"}, {Name: "X-Team", Value: "tools-demo-team"}}},
		{Name: "files", Command: "/bin/werkbuch-runner", Args: []string{"mcp-start", "/empty", "/bin/npx", "files-mcp@1.0.0"}, Env: []protocol.NameValue{{Name: "FILES_KEY", Value: "files-demo-key-1337"}}},
	}}
	joined := strings.Join(Args(j), " ")
	for _, secret := range []string{"crm-demo-key-4711", "tools-demo-team", "files-demo-key-1337"} {
		if strings.Contains(joined, secret) {
			t.Fatalf("%s on the command line: %s", secret, joined)
		}
	}
	for _, want := range []string{
		`mcp_servers.crm={url="https://crm.example.com/mcp",env_http_headers={"Authorization"="WERKBUCH_MCP_0_HEADER_0","X-Team"="WERKBUCH_MCP_0_HEADER_1"}}`,
		`mcp_servers.files={command="/bin/werkbuch-runner",args=["mcp-start","/empty","/bin/npx","files-mcp@1.0.0"],env_vars=["WERKBUCH_MCP_1_ENV_FILES_KEY"],env={WERKBUCH_MCP_PREFIX="WERKBUCH_MCP_1_ENV_"},startup_timeout_sec=60}`,
		`shell_environment_policy.filters."WERKBUCH_MCP_*"="exclude"`,
	} {
		if !strings.Contains(joined, want) {
			t.Fatalf("args lack %s: %s", want, joined)
		}
	}
	env := Adapter{}.Env(j)
	if !slices.Equal(env, []string{"WERKBUCH_MCP_0_HEADER_0=Bearer crm-demo-key-4711", "WERKBUCH_MCP_0_HEADER_1=tools-demo-team", "WERKBUCH_MCP_1_ENV_FILES_KEY=files-demo-key-1337"}) {
		t.Fatalf("env %v", env)
	}
	// without servers neither a table nor the filter
	if plain := strings.Join(Args(adapters.Job{Run: r}), " "); strings.Contains(plain, "WERKBUCH_MCP") || (Adapter{}).Env(adapters.Job{Run: r}) != nil {
		t.Fatalf("args %s", plain)
	}
	// TOML basic strings: a quote or a control character in an argument stays inside its string
	if got := toml("a\"b\x01"); got != `"a\"b\u0001"` {
		t.Fatal(got)
	}
}

func TestMachineWithoutAnAnswerNamesNone(t *testing.T) {
	if got := (Adapter{}).Machine(context.Background(), adapters.Job{Binary: "/usr/bin/false", Dir: t.TempDir()}); got != nil {
		t.Fatal(got)
	}
}
