package git

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

// checkouts is a Manager whose checkouts the test can remove again (they are read-only).
func checkouts(t *testing.T) *Manager {
	m := &Manager{Data: t.TempDir()}
	t.Cleanup(func() { writable(m.CheckoutsDir()) })
	return m
}

func TestCheckoutsStayAndFetchOnlyWhatIsNew(t *testing.T) {
	ctx := context.Background()
	web, shop := Origin(t), Origin(t)
	m := checkouts(t)
	list := []Checkout{{Name: "WEB", Repo: web, Branch: "main"}, {Name: "SHOP", Repo: shop, Branch: "main"}}
	ws, problems, err := m.Checkouts(ctx, list)
	if err != nil || len(problems) > 0 {
		t.Fatal(err, problems)
	}
	if ws.Dir != m.CheckoutsDir() || ws.Temporary || ws.Repo {
		t.Fatalf("%+v", ws)
	}
	gitDir, _ := os.Stat(filepath.Join(ws.Dir, "WEB", ".git"))
	if got := sh(t, filepath.Join(ws.Dir, "WEB"), "rev-parse", "HEAD"); got != sh(t, web, "rev-parse", "main") {
		t.Fatalf("head %s", got)
	}

	os.WriteFile(filepath.Join(web, "b.txt"), []byte("b"), 0o644)
	sh(t, web, "add", ".")
	sh(t, web, "commit", "--quiet", "-m", "second")
	if _, problems, err := m.Checkouts(ctx, list); err != nil || len(problems) > 0 {
		t.Fatal(err, problems)
	}
	again, _ := os.Stat(filepath.Join(ws.Dir, "WEB", ".git"))
	if !os.SameFile(gitDir, again) {
		t.Fatal("the second round cloned again instead of fetching")
	}
	if got := sh(t, filepath.Join(ws.Dir, "WEB"), "rev-parse", "HEAD"); got != sh(t, web, "rev-parse", "main") {
		t.Fatalf("the new commit did not come: %s", got)
	}
	if names := m.ListCheckouts(ctx); len(names) != 2 || names[0].Name != "SHOP" || names[1].Name != "WEB" || names[1].Head == "" || names[1].Fetched.IsZero() {
		t.Fatalf("%+v", names)
	}
	// git reads in the read-only checkout
	if log := sh(t, filepath.Join(ws.Dir, "WEB"), "log", "--oneline"); !strings.Contains(log, "second") {
		t.Fatal(log)
	}
}

func TestCheckoutsAreReadOnly(t *testing.T) {
	if os.Geteuid() == 0 {
		t.Skip("root writes into read-only folders")
	}
	ctx := context.Background()
	web := Origin(t)
	// a symlink of the repo points outside: its target keeps its mode
	outside := filepath.Join(t.TempDir(), "outside.txt")
	os.WriteFile(outside, []byte("x"), 0o644)
	os.Symlink(outside, filepath.Join(web, "link"))
	sh(t, web, "add", ".")
	sh(t, web, "commit", "--quiet", "-m", "link")
	m := checkouts(t)
	ws, _, err := m.Checkouts(ctx, []Checkout{{Name: "WEB", Repo: web, Branch: "main"}})
	if err != nil {
		t.Fatal(err)
	}
	dir := filepath.Join(ws.Dir, "WEB")
	for _, path := range []string{filepath.Join(dir, "README.md"), filepath.Join(dir, "new.txt"), filepath.Join(dir, ".git", "config"), filepath.Join(ws.Dir, "new.txt")} {
		if err := os.WriteFile(path, []byte("changed"), 0o644); err == nil {
			t.Errorf("wrote %s", path)
		}
	}
	if st, _ := os.Stat(outside); st.Mode().Perm() != 0o644 {
		t.Fatalf("the target of a symlink changed: %v", st.Mode())
	}

	// what a round changed anyway (chmod back) goes with the next one
	os.Chmod(dir, 0o755)
	os.WriteFile(filepath.Join(dir, "left.txt"), []byte("x"), 0o644)
	if _, _, err := m.Checkouts(ctx, []Checkout{{Name: "WEB", Repo: web, Branch: "main"}}); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(dir, "left.txt")); err == nil {
		t.Fatal("a file of a round stayed")
	}
}

func TestCheckoutsNoLongerNamedStayAWhileAndAFailureStaysOne(t *testing.T) {
	ctx := context.Background()
	web, shop := Origin(t), Origin(t)
	m := checkouts(t)
	if _, _, err := m.Checkouts(ctx, []Checkout{{Name: "WEB", Repo: web, Branch: "main"}, {Name: "SHOP", Repo: shop, Branch: "main"}}); err != nil {
		t.Fatal(err)
	}
	_, problems, err := m.Checkouts(ctx, []Checkout{
		{Name: "WEB", Repo: filepath.Join(t.TempDir(), "gone"), Branch: "main"},
		{Name: "../x", Repo: shop, Branch: "main"},
		{Name: "NEW", Repo: shop, Branch: "-x"},
	})
	if err != nil || len(problems) != 3 {
		t.Fatal(err, problems)
	}
	if names := m.ListCheckouts(ctx); len(names) != 2 || names[0].Name != "SHOP" || names[1].Name != "WEB" || names[1].Head == "" {
		t.Fatalf("SHOP, no longer named, stays for a while, WEB stays as it was: %+v", names)
	}
	gitDir, _ := os.Stat(filepath.Join(m.CheckoutsDir(), "SHOP", ".git"))
	// named again, SHOP only fetches
	if _, problems, err := m.Checkouts(ctx, []Checkout{{Name: "SHOP", Repo: shop, Branch: "main"}}); err != nil || len(problems) > 0 {
		t.Fatal(err, problems)
	}
	if again, _ := os.Stat(filepath.Join(m.CheckoutsDir(), "SHOP", ".git")); !os.SameFile(gitDir, again) {
		t.Fatal("SHOP was cloned again")
	}
	// WEB, not fetched for KeepFor and not named, goes
	old := time.Now().Add(-KeepFor - time.Hour)
	for _, f := range []string{"FETCH_HEAD", "packed-refs", "HEAD"} {
		os.Chtimes(filepath.Join(m.CheckoutsDir(), "WEB", ".git", f), old, old)
	}
	if _, _, err := m.Checkouts(ctx, []Checkout{{Name: "SHOP", Repo: shop, Branch: "main"}}); err != nil {
		t.Fatal(err)
	}
	if names := m.ListCheckouts(ctx); len(names) != 1 || names[0].Name != "SHOP" {
		t.Fatalf("WEB goes after KeepFor: %+v", names)
	}
}

func TestACheckoutWhoseTokenFailsStaysAsItWas(t *testing.T) {
	ctx := context.Background()
	web := Origin(t)
	m := checkouts(t)
	if _, _, err := m.Checkouts(ctx, []Checkout{{Name: "WEB", Repo: web, Branch: "main"}}); err != nil {
		t.Fatal(err)
	}
	before, _ := os.Stat(filepath.Join(m.CheckoutsDir(), "WEB", ".git"))
	_, problems, err := m.Checkouts(ctx, []Checkout{{Name: "WEB", Repo: web, Branch: "main", Hold: errors.New("git token: a git token with a character no token has")}})
	if err != nil || len(problems) != 1 || !strings.Contains(problems[0].Error(), "WEB: git token") {
		t.Fatal(err, problems)
	}
	if after, err := os.Stat(filepath.Join(m.CheckoutsDir(), "WEB", ".git")); err != nil || !os.SameFile(before, after) {
		t.Fatal("the checkout went although werkbuch still names it")
	}
}
