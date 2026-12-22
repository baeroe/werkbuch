package executor

import (
	"context"
	"fmt"
	"io/fs"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/baeroe/werkbuch/runner/internal/fakegit"
	"github.com/baeroe/werkbuch/runner/internal/git"
	"github.com/baeroe/werkbuch/runner/internal/protocol"
)

// firstToken and renewed are made-up installation tokens in the form GitHub gives since 2026 (A730): `ghs_<app>_<JWT>`,
// about 520 characters with two dots.
var firstToken = jwtToken("first0001")

func jwtToken(seed string) string {
	return "ghs_123456_eyJhbGciOiJSUzI1NiIsInR5cCI6IkpXVCJ9." + strings.Repeat("eyJpc3MiOiIxMjM0NTYi"+seed, 12) + "." + strings.Repeat("sig-_"+seed, 15)
}

func renewed(n int) string { return jwtToken(fmt.Sprintf("renewed%08d", n)) }

// gitWorld is a world whose project has a repository on a fake GitHub remote that takes a token until it expires.
type gitWorld struct {
	*world
	remote *fakegit.Server
	url    string
	env    string

	mu     sync.Mutex
	issued []string
}

func newGitWorld(t *testing.T) *gitWorld {
	w := &gitWorld{world: newWorld(t)}
	fg, err := fakegit.New(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(fg.Close)
	w.remote = fg
	if w.url, err = fg.Seed("origin"); err != nil {
		t.Fatal(err)
	}
	w.env = filepath.Join(t.TempDir(), "env")
	t.Setenv("FAKE_ENV", w.env)
	// no helper of the machine answers in a test
	t.Setenv("GIT_CONFIG_GLOBAL", filepath.Join(t.TempDir(), "gitconfig"))
	w.x.RenewRetry = 100 * time.Millisecond
	return w
}

// claim queues a run with git: the first token lives `life`, werkbuch renews it `before` its end.
func (w *gitWorld) claim(id, prompt string, life time.Duration) protocol.Run {
	expires := time.Now().Add(life)
	w.remote.Accept(firstToken, expires)
	return w.run(id, protocol.Work, prompt, func(r *protocol.Run) {
		r.Git = &protocol.Git{RepoURL: w.url, Token: firstToken, ExpiresAt: &expires}
	})
}

// renewEvery hands out a new token of the given life on every renewal, after `fail` answers of 503.
func (w *gitWorld) renewEvery(life time.Duration, fail int) {
	w.fake.RenewGit = func(_ string, n int) (*protocol.Git, int, string) {
		if n <= fail {
			return nil, 503, "github_unavailable"
		}
		token, expires := renewed(n), time.Now().Add(life)
		w.remote.Accept(token, expires)
		w.mu.Lock()
		w.issued = append(w.issued, token)
		w.mu.Unlock()
		return &protocol.Git{RepoURL: w.url, Token: token, ExpiresAt: &expires}, 0, ""
	}
}

// story logs (with -v) what happened, the tokens as labels: the requests of the remote, the lines werkbuch got and what
// the runner logged of the token.
func (w *gitWorld) story(id string, started time.Time) {
	w.t.Helper()
	label := func(token string) string {
		for i, t := range w.tokens() {
			if t == token {
				if i == 0 {
					return "token #1 (claim)"
				}
				return fmt.Sprintf("token #%d (renewed)", i+1)
			}
		}
		return "unknown token"
	}
	for _, r := range w.remote.Requests() {
		what, verdict := "fetch", "accepted"
		if r.Push {
			what = "push "
		}
		if !r.Allowed {
			verdict = "refused"
		}
		w.t.Logf("remote  +%5.2fs  %s  %-18s %s", r.At.Sub(started).Seconds(), what, label(r.Token), verdict)
	}
	for _, e := range w.fake.State(id).Events {
		if strings.Contains(e.Text, "git token") || strings.Contains(e.Text, "working in") {
			w.t.Logf("event   %s: %s", e.Kind, e.Text)
		}
	}
	for _, line := range strings.Split(w.log.String(), "\n") {
		if strings.Contains(line, "git token") || strings.Contains(line, "run ended") {
			w.t.Logf("runner  %s", line[strings.Index(line, "level="):])
		}
	}
}

func (w *gitWorld) tokens() []string {
	w.mu.Lock()
	defer w.mu.Unlock()
	return append([]string{firstToken}, w.issued...)
}

// leaks fails when any token shows in the log of the runner, the arguments or the environment of the CLI, or the
// events werkbuch got.
func (w *gitWorld) leaks(id string) {
	w.t.Helper()
	args, _ := os.ReadFile(w.args)
	env, _ := os.ReadFile(w.env)
	for _, token := range w.tokens() {
		for where, text := range map[string]string{"log": w.log.String(), "args": string(args), "env": string(env), "events": w.texts(id)} {
			if strings.Contains(text, token) {
				w.t.Fatalf("a git token in the %s", where)
			}
		}
	}
	for _, line := range strings.Split(string(env), "\n") {
		if strings.HasPrefix(line, "GH_TOKEN=") && line != "GH_TOKEN=" || strings.HasPrefix(line, "GITHUB_TOKEN=") && line != "GITHUB_TOKEN=" {
			w.t.Fatal("a token for gh in the environment of the CLI")
		}
	}
}

func TestRenewsTheGitTokenWhileTheAgentWorks(t *testing.T) {
	w := newGitWorld(t)
	w.x.RenewBefore = 1500 * time.Millisecond
	w.renewEvery(2*time.Second, 1)
	t.Setenv("FAKE_PUSH_DELAY", "2.5")
	started := time.Now()
	run := w.claim("01renew", "awaitrenew commit", 2*time.Second)
	e, status := w.execute(run)
	w.story(run.ID, started)
	if status != protocol.Succeeded {
		t.Fatalf("status %q\n%s", status, w.log.String())
	}
	// the CLI started with the first token and pushed after it ran out: git asked the helper, the helper read the file
	branch := "agent/WEB-1-a-thing"
	if w.remote.Head("origin", branch) == "" {
		t.Fatalf("not pushed to the remote of werkbuch\n%s", w.log.String())
	}
	var pushes, refused int
	for _, r := range w.remote.Requests() {
		if !r.Push {
			continue
		}
		if !r.Allowed {
			refused++
			continue
		}
		pushes++
		if r.Token == firstToken || !r.At.After(started.Add(2*time.Second)) {
			t.Fatalf("pushed with the first token or before it ran out (%v)", r.At.Sub(started))
		}
	}
	if pushes == 0 || refused != 0 {
		t.Fatalf("pushes %d, refused %d", pushes, refused)
	}
	// a local repository of config.yaml (A491) is only the fallback without git
	if out, _ := exec.Command("git", "-C", w.origin, "rev-parse", "--verify", "--quiet", branch).Output(); len(out) > 0 {
		t.Fatal("pushed to the local repository")
	}
	if st := w.fake.State(run.ID); st.Renewals < 3 {
		t.Fatalf("renewals %d (one 503, then at least two)", st.Renewals)
	}
	if !strings.Contains(w.texts(run.ID), "system:git token renewed, valid until ") {
		t.Fatalf("no line of the renewal:\n%s", w.texts(run.ID))
	}
	if !strings.Contains(w.log.String(), "git token renewal failed, again") {
		t.Fatal("the 503 was not tried again")
	}
	w.leaks(run.ID)
	env, _ := os.ReadFile(w.env)
	file := ""
	for _, line := range strings.Split(string(env), "\n") {
		if v, ok := strings.CutPrefix(line, "WERKBUCH_GIT_TOKEN_FILE="); ok {
			file = v
		}
	}
	if !strings.Contains(file, "werkbuch-run-") || filepath.Base(file) != "git-token" {
		t.Fatalf("token file %q", file)
	}
	if _, err := os.Stat(file); !os.IsNotExist(err) {
		t.Fatal("the token file outlived the run")
	}
	if !strings.Contains(string(env), "GH_CONFIG_DIR="+filepath.Join(filepath.Dir(file), "gh")+"\n") {
		t.Fatal("gh does not read the token of the run")
	}
	if e.Summary().Result != protocol.Succeeded {
		t.Fatalf("%+v", e.Summary())
	}
}

func TestReplacedOnRenewalStopsTheRun(t *testing.T) {
	w := newGitWorld(t)
	w.x.RenewBefore = 700 * time.Millisecond
	w.fake.RenewGit = func(string, int) (*protocol.Git, int, string) { return nil, 409, "run_replaced" }
	started := time.Now()
	run := w.claim("01gone", "sleep", time.Second)
	e, status := w.execute(run)
	w.story(run.ID, started)
	if status != "" || w.fake.State(run.ID).Result != nil || e.Summary().Result != replaced {
		t.Fatalf("status %q, result %v, summary %+v", status, w.fake.State(run.ID).Result, e.Summary())
	}
	w.leaks(run.ID)
}

func TestOtherRefusalsOnlyEndTheRenewal(t *testing.T) {
	for _, reason := range []string{"no_repository", "repository_unavailable", "run_canceling", "merge_guard_open"} {
		t.Run(reason, func(t *testing.T) {
			w := newGitWorld(t)
			w.x.RenewBefore = 5900 * time.Millisecond
			w.fake.RenewGit = func(string, int) (*protocol.Git, int, string) { return nil, 409, reason }
			started := time.Now()
			run := w.claim("01"+strings.ReplaceAll(reason, "_", ""), "nap commit", 6*time.Second)
			_, status := w.execute(run)
			w.story(run.ID, started)
			if status != protocol.Succeeded {
				t.Fatalf("status %q\n%s", status, w.log.String())
			}
			if n := w.fake.State(run.ID).Renewals; n != 1 {
				t.Fatalf("renewals %d", n)
			}
			if !strings.Contains(w.texts(run.ID), "error:git token not renewed: 409 "+reason) {
				t.Fatalf("no line:\n%s", w.texts(run.ID))
			}
			// the push of the nap went with the first token, still valid
			if w.remote.Head("origin", "agent/WEB-1-a-thing") == "" {
				t.Fatal("not pushed")
			}
			w.leaks(run.ID)
		})
	}
}

func TestGhCalledByItsPathGetsTheTokenOfTheRun(t *testing.T) {
	w := newGitWorld(t)
	dir := t.TempDir()
	gh, seen := filepath.Join(dir, "gh"), filepath.Join(dir, "seen")
	// a fake gh as gh reads its token: GH_TOKEN, GITHUB_TOKEN, else hosts.yml of GH_CONFIG_DIR
	os.WriteFile(gh, []byte("#!/bin/sh\ntok=${GH_TOKEN:-$GITHUB_TOKEN}\n[ -z \"$tok\" ] && tok=$(sed -n 's/^    oauth_token: \"\\(.*\\)\"$/\\1/p' \"$GH_CONFIG_DIR/hosts.yml\")\nprintf '%s' \"$tok\" > "+seen+"\n"), 0o700)
	t.Setenv("FAKE_GH", gh)
	// gh of the machine is logged in as someone else
	t.Setenv("GH_TOKEN", "gho_machinetokenmachinetoken0001")
	t.Setenv("GITHUB_TOKEN", "gho_machinetokenmachinetoken0002")
	run := w.claim("01gh", "usegh", time.Hour)
	if _, status := w.execute(run); status != protocol.Succeeded {
		t.Fatalf("status %q\n%s", status, w.log.String())
	}
	got, _ := os.ReadFile(seen)
	if string(got) != firstToken {
		t.Fatal("gh did not get the token of the run")
	}
	// an hour of life: nothing to renew yet
	if n := w.fake.State(run.ID).Renewals; n != 0 {
		t.Fatalf("renewals %d", n)
	}
	w.leaks(run.ID)
}

func TestALightRunGetsNeitherTheGitTokenNorGh(t *testing.T) {
	w := newGitWorld(t)
	listing, ghDir := filepath.Join(t.TempDir(), "ls"), filepath.Join(t.TempDir(), "ghdir")
	t.Setenv("FAKE_LS", listing)
	t.Setenv("FAKE_GHDIR", ghDir)
	// gh of the machine is logged in as someone else
	t.Setenv("GH_TOKEN", "gho_machinetokenmachinetoken0001")
	t.Setenv("GITHUB_TOKEN", "gho_machinetokenmachinetoken0002")
	// the daemon (or a run it sits in) has git's credential setup in its environment
	t.Setenv("WERKBUCH_GIT_TOKEN_FILE", "/some/file")
	t.Setenv("GIT_CONFIG_COUNT", "2")
	t.Setenv("GIT_CONFIG_KEY_0", "core.pager") // GIT_CONFIG_COUNT counts from 0: git refuses a missing key
	t.Setenv("GIT_CONFIG_VALUE_0", "cat")
	t.Setenv("GIT_CONFIG_KEY_1", "credential.https://github.com.helper")
	t.Setenv("GIT_CONFIG_VALUE_1", "!f")
	t.Setenv("GIT_CONFIG_PARAMETERS", "'credential.helper=!f'")
	t.Setenv("GH_CONFIG_DIR", "/some/dir")
	expires := time.Now().Add(time.Hour)
	w.remote.Accept(firstToken, expires)
	run := w.run("01look", protocol.Review, "review", func(r *protocol.Run) {
		r.Git = &protocol.Git{RepoURL: w.url, Token: firstToken, ExpiresAt: &expires}
	})
	if _, status := w.execute(run); status != protocol.Succeeded {
		t.Fatalf("status %q\n%s", status, w.log.String())
	}
	// the runner cloned with the token
	fetched := false
	for _, r := range w.remote.Requests() {
		fetched = fetched || r.Token == firstToken && r.Allowed
	}
	env, _ := os.ReadFile(w.env)
	files, _ := os.ReadFile(listing)
	if !fetched || strings.Contains(string(env), "WERKBUCH_GIT_TOKEN_FILE") || strings.Contains(string(env), "credential.http") || strings.Contains(string(env), "GIT_CONFIG_PARAMETERS") || strings.Contains(string(env), "/some/") {
		t.Fatalf("fetched %v, env of the light run:\n%s", fetched, env)
	}
	// closed: no helper, an empty gh, no token variable of the machine
	for _, want := range []string{"\nGIT_CONFIG_COUNT=1\n", "\nGIT_CONFIG_KEY_0=credential.helper\n", "\nGIT_CONFIG_VALUE_0=\n", "\nGH_TOKEN=\n", "\nGITHUB_TOKEN=\n", "\nGH_ENTERPRISE_TOKEN=\n", "\nGITHUB_ENTERPRISE_TOKEN=\n", "\nGH_CONFIG_DIR="} {
		if !strings.Contains("\n"+string(env), want) {
			t.Fatalf("no %q in the env of the light run", strings.TrimSpace(want))
		}
	}
	if ghFiles, err := os.ReadFile(ghDir); err != nil || len(ghFiles) != 0 {
		t.Fatalf("gh config of the light run: %q %v", ghFiles, err)
	}
	if len(files) == 0 || strings.Contains(string(files), "git-token") || strings.Contains(string(files), "gh") {
		t.Fatalf("the light run may read %q", files)
	}
	w.leaks(run.ID)
}

func TestATokenRunningOutIsRenewedBeforeTheClone(t *testing.T) {
	w := newGitWorld(t)
	w.renewEvery(time.Hour, 0)
	issue := w.fake.RenewGit
	w.fake.RenewGit = func(id string, n int) (*protocol.Git, int, string) {
		time.Sleep(300 * time.Millisecond) // GitHub takes its time: a clone in the background would be faster
		return issue(id, n)
	}
	// the claim's token runs out at once (a run that waited long for its slot)
	expires := time.Now().Add(50 * time.Millisecond)
	w.remote.Accept(firstToken, expires)
	started := time.Now()
	run := w.run("01late", protocol.Work, "commit", func(r *protocol.Run) {
		r.Git = &protocol.Git{RepoURL: w.url, Token: firstToken, ExpiresAt: &expires}
	})
	_, status := w.execute(run)
	w.story(run.ID, started)
	if status != protocol.Succeeded {
		t.Fatalf("status %q\n%s", status, w.log.String())
	}
	requests := w.remote.Requests()
	if len(requests) == 0 || requests[0].Token != renewed(1) || w.remote.Head("origin", "agent/WEB-1-a-thing") == "" {
		t.Fatalf("the clone went with the old token or nothing was pushed (%d requests)", len(requests))
	}
	if n := w.fake.State(run.ID).Renewals; n != 1 {
		t.Fatalf("renewals %d", n)
	}
	w.leaks(run.ID)
}

func TestARenewalThatKeepsFailingEndsAfterTheExpiry(t *testing.T) {
	w := newGitWorld(t)
	w.x.RenewBefore = 90 * time.Millisecond
	w.x.RenewRetry = time.Millisecond
	w.renewEvery(time.Hour, 1000) // GitHub answers 503 for good
	run := w.claim("01down", "sleep", 100*time.Millisecond)
	w.remote.Accept(firstToken, time.Now().Add(time.Hour)) // the clone still works, only werkbuch's expiry counts here
	e := NewExecution(run)
	done := make(chan string, 1)
	go func() { done <- w.x.Run(context.Background(), e) }()
	line := fmt.Sprintf("error:git token not renewed: %d failures after it ran out, last: 503 github_unavailable", GiveUpAfter)
	for until := time.Now().Add(15 * time.Second); !strings.Contains(w.texts(run.ID), line); time.Sleep(20 * time.Millisecond) {
		if time.Now().After(until) {
			t.Fatalf("no line:\n%s\n%s", w.texts(run.ID), w.log.String())
		}
	}
	n := w.fake.State(run.ID).Renewals
	time.Sleep(300 * time.Millisecond)
	if w.fake.State(run.ID).Renewals != n {
		t.Fatal("asked again after giving up")
	}
	// the run went on with the token it had
	if e.Finished() {
		t.Fatal("giving up ended the run")
	}
	e.Cancel()
	status := <-done
	w.story(run.ID, e.Started)
	if status != protocol.Canceled {
		t.Fatalf("status %q", status)
	}
	w.leaks(run.ID)
}

func TestARenewalOutlastsAnUpdateOfWerkbuch(t *testing.T) {
	// werkbuch does not answer past the expiry for longer than GiveUpAfter failures take: the renewal waits (WEBU-97)
	for _, down := range []int{http.StatusBadGateway, http.StatusNotFound} { // 404: Traefik without the route of the container
		t.Run(http.StatusText(down), func(t *testing.T) { renewalOutlasts(t, down) })
	}
}

func renewalOutlasts(t *testing.T, down int) {
	w := newGitWorld(t)
	w.x.RenewBefore = 90 * time.Millisecond
	w.x.RenewRetry = time.Millisecond
	w.x.Retry = 5 * time.Second
	w.renewEvery(time.Hour, 0)
	run := w.claim("01update", "awaitrenew commit", 600*time.Millisecond)
	w.fake.DownWith(time.Now().Add(2*time.Second), down) // from before the renewal to well past the expiry
	t.Setenv("FAKE_PUSH_DELAY", "0")
	started := time.Now()
	_, status := w.execute(run)
	w.story(run.ID, started)
	if status != protocol.Succeeded || strings.Contains(w.texts(run.ID), "not renewed") || w.remote.Head("origin", "agent/WEB-1-a-thing") == "" {
		t.Fatalf("status %q\n%s\n%s", status, w.texts(run.ID), w.log.String())
	}
	w.leaks(run.ID)
}

func TestARenewalGivesUpWhenWerkbuchStaysAway(t *testing.T) {
	w := newGitWorld(t)
	w.x.RenewBefore = 90 * time.Millisecond
	w.x.RenewRetry = time.Millisecond
	w.x.Retry = 300 * time.Millisecond
	w.renewEvery(time.Hour, 0)
	run := w.claim("01away", "sleep", 600*time.Millisecond)
	w.remote.Accept(firstToken, time.Now().Add(time.Hour))
	w.fake.Down(time.Now().Add(time.Hour))
	e := NewExecution(run)
	done := make(chan string, 1)
	go func() { done <- w.x.Run(context.Background(), e) }()
	for until := time.Now().Add(15 * time.Second); !strings.Contains(w.log.String(), "werkbuch unreachable for 300ms after it ran out"); time.Sleep(20 * time.Millisecond) {
		if time.Now().After(until) {
			t.Fatalf("no give-up:\n%s", w.log.String())
		}
	}
	if e.Finished() {
		t.Fatal("giving up ended the run")
	}
	w.fake.Down(time.Time{})
	e.Cancel()
	<-done
}

// TestRoundReadsCheckoutsOfTwoInstallations is the acceptance of WEBU-255: a round of the manager with two repos, each
// with the token of its own installation, reads read-only checkouts that stay; the second round only fetches, and the
// round never sees a token.
func TestRoundReadsCheckoutsOfTwoInstallations(t *testing.T) {
	w := newGitWorld(t)
	// the checkouts are read-only: write again, so the temporary folder goes
	t.Cleanup(func() {
		filepath.WalkDir(w.x.Git.CheckoutsDir(), func(path string, d fs.DirEntry, err error) error {
			if err == nil && d.IsDir() {
				os.Chmod(path, 0o700)
			}
			return nil
		})
	})
	shop, err := w.remote.Seed("shop")
	if err != nil {
		t.Fatal(err)
	}
	webToken, shopToken := jwtToken("webinst01"), jwtToken("shopinst1")
	expires := time.Now().Add(time.Hour)
	w.remote.Accept(webToken, expires)
	w.remote.Accept(shopToken, expires)
	round := filepath.Join(t.TempDir(), "round")
	t.Setenv("FAKE_ROUND", round)
	prompt := filepath.Join(t.TempDir(), "prompt")
	t.Setenv("FAKE_PROMPT", prompt)
	claim := func(id string) protocol.Run {
		return w.run(id, protocol.Manage, "readcheckouts", func(r *protocol.Run) {
			r.Light, r.Project, r.Item, r.Thread = true, protocol.ProjectRef{}, nil, nil
			r.Repositories = []protocol.Repository{
				{Project: protocol.ProjectRef{ID: "01p", Identifier: "WEB"}, FullName: "feldwerk/web", RepoURL: w.url, DefaultBranch: "main", Token: webToken, ExpiresAt: &expires},
				{Project: protocol.ProjectRef{ID: "01q", Identifier: "SHOP"}, FullName: "feldwerk-shop/shop", RepoURL: shop, DefaultBranch: "main", Token: shopToken, ExpiresAt: &expires},
			}
		})
	}

	// where the sandbox of a round was not seen holding, the round does not start (WEBU-281)
	w.x.OS = "linux"
	if _, status := w.execute(claim("01round0")); status != protocol.Failed || !strings.Contains(*w.fake.State("01round0").Result.Error, "macOS only") || len(w.remote.Requests()) > 0 {
		t.Fatalf("status %q, %+v", status, w.fake.State("01round0").Result)
	}
	w.x.OS = "darwin"
	if _, status := w.execute(claim("01round1")); status != protocol.Succeeded {
		t.Fatalf("status %q\n%s\n%s", status, w.texts("01round1"), w.log.String())
	}
	dir := w.x.Git.CheckoutsDir()
	if len(w.remote.Requests()) < 2 {
		t.Fatalf("both repos came from the remote: %+v", w.remote.Requests())
	}
	for _, r := range w.remote.Requests() {
		want := map[bool]string{true: webToken, false: shopToken}[strings.HasPrefix(r.Path, "/origin.git/")]
		if r.Token != want || !r.Allowed || r.Push {
			t.Fatalf("%s fetched with the token of another installation (or pushed): %+v", r.Path, r)
		}
	}
	seen, _ := os.ReadFile(round)
	if want := "dir SHOP/ " + w.remote.Head("shop", "main") + "\ndir WEB/ " + w.remote.Head("origin", "main") + "\n"; string(seen) != want {
		t.Fatalf("the round read, wrote or fetched otherwise:\n%s\nwant\n%s", seen, want)
	}
	asked, _ := os.ReadFile(prompt)
	if !strings.Contains(string(asked), "- web/: feldwerk/web at main (") || !strings.Contains(string(asked), "- shop/: feldwerk-shop/shop at main (") {
		t.Fatalf("the prompt names the checkouts: %s", asked)
	}
	env, _ := os.ReadFile(w.env)
	for _, path := range []string{w.env, filepath.Join(dir, "WEB", ".git", "config"), filepath.Join(dir, "SHOP", ".git", "config")} {
		data, _ := os.ReadFile(path)
		if strings.Contains(string(data), webToken) || strings.Contains(string(data), shopToken) || strings.Contains(string(data), "ghs_") {
			t.Fatalf("a token in %s", path)
		}
	}
	if strings.Contains(string(env), git.TokenFileEnv) || !strings.Contains(string(env), "GH_TOKEN=\n") || !strings.Contains(string(env), "GIT_CONFIG_VALUE_0=\n") {
		t.Fatalf("the round has git or gh with a token:\n%s", env)
	}
	before, _ := os.Stat(filepath.Join(dir, "WEB", ".git"))

	head, err := w.remote.Commit("origin", "second.txt")
	if err != nil {
		t.Fatal(err)
	}
	os.Remove(round)
	if _, status := w.execute(claim("01round2")); status != protocol.Succeeded {
		t.Fatalf("second round %q\n%s", status, w.texts("01round2"))
	}
	after, _ := os.Stat(filepath.Join(dir, "WEB", ".git"))
	if seen, _ := os.ReadFile(round); !os.SameFile(before, after) || !strings.Contains(string(seen), "dir WEB/ "+head+"\n") {
		t.Fatalf("the second round fetched the new commit into the same checkout: %s", seen)
	}
}

func TestRunReadsTheOtherReposOfItsProject(t *testing.T) {
	w := newGitWorld(t)
	shop, err := w.remote.Seed("shop")
	if err != nil {
		t.Fatal(err)
	}
	readToken := jwtToken("readinst1")
	expires := time.Now().Add(time.Hour)
	w.remote.Accept(readToken, expires)
	// as GitHub scopes them: the token of the run reaches its repo, the reading one the other
	w.remote.Limit(firstToken, "origin")
	w.remote.Limit(readToken, "shop")
	round := filepath.Join(t.TempDir(), "round")
	t.Setenv("FAKE_ROUND", round)
	prompt := filepath.Join(t.TempDir(), "prompt")
	t.Setenv("FAKE_PROMPT", prompt)
	w.remote.Accept(firstToken, expires)
	run := w.run("01reads1", protocol.Work, "readrepos", func(r *protocol.Run) {
		r.Git = &protocol.Git{RepoURL: w.url, Token: firstToken, ExpiresAt: &expires}
		r.Repositories = []protocol.Repository{
			{FullName: "feldwerk/shop", RepoURL: shop, DefaultBranch: "main", Token: readToken, ExpiresAt: &expires},
			{FullName: "feldwerk/gone", RepoURL: w.remote.URL + "/gone.git", DefaultBranch: "main", Token: readToken, ExpiresAt: &expires},
		}
	})

	if _, status := w.execute(run); status != protocol.Succeeded {
		t.Fatalf("status %q\n%s\n%s", status, w.texts("01reads1"), w.log.String())
	}
	seen, _ := os.ReadFile(round)
	if want := "read shop " + w.remote.Head("shop", "main") + "\n"; string(seen) != want {
		t.Fatalf("the run read or pushed otherwise:\n%s\nwant\n%s\n%s", seen, want, w.texts("01reads1"))
	}
	asked, _ := os.ReadFile(prompt)
	if !strings.Contains(string(asked), "/repos/shop: feldwerk/shop at main") || strings.Contains(string(asked), "feldwerk/gone") {
		t.Fatalf("the prompt names the repo that was cloned: %s", asked)
	}
	if !strings.Contains(w.texts("01reads1"), "checkout gone: ") {
		t.Fatalf("the repo that failed is in the log: %s", w.texts("01reads1"))
	}
	refused := false
	for _, r := range w.remote.Requests() {
		if strings.HasPrefix(r.Path, "/shop.git/") && r.Allowed && (r.Push || r.Token != readToken) {
			t.Fatalf("shop was reached with another token or pushed to: %+v", r)
		}
		refused = refused || strings.HasPrefix(r.Path, "/shop.git/") && r.Push && r.Token == firstToken && !r.Allowed
	}
	if !refused {
		t.Fatalf("the push from the clone went out with the token of the run and was refused: %+v", w.remote.Requests())
	}
	env, _ := os.ReadFile(w.env)
	if strings.Contains(string(env), readToken) {
		t.Fatal("the reading token reached the run")
	}
}
