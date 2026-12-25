@tool @tool_siteguardian @javascript
Feature: See only what the own rights allow
  In order to share the work without sharing all rights
  As an administrator
  I need separate rights for looking, planning and cleaning up

  Background:
    Given the following "users" exist:
      | username | firstname | lastname |
      | viewer   | Vera      | Viewer   |
      | oldboss  | Otto      | Oldboss  |
    And the following "roles" exist:
      | name   | shortname | context_system |
      | Looker | looker    | 1              |
    And the following "permission overrides" exist:
      | capability             | permission | role   | contextlevel | reference |
      | tool/siteguardian:view | Allow      | looker | System       |           |
      | moodle/site:configview | Allow      | looker | System       |           |
    And the following "role assigns" exist:
      | user    | role    | contextlevel | reference |
      | viewer  | looker  | System       |           |
      | oldboss | manager | System       |           |
    And the user "oldboss" has not logged in for "200" days
    And 1 old draft files exist
    And I run the scheduled task "\tool_siteguardian\task\daily_hygiene_scan"

  Scenario: A person who may only look finds the page but no buttons for changes
    Given I am on the "Homepage" page logged in as "viewer"
    When I navigate to "Server > Site Guardian" in site administration
    Then I should see "Old draft files"
    And I should not see "Preview" in the "Old draft files" "list_item"
    When I click on "Courses" "link" in the ".siteguardian-tabs" "css_element"
    Then I should not see "Add policy"

  Scenario: Take away a role that nobody uses and accept the rest as reviewed
    Given I am on the "tool_siteguardian > Rights" page logged in as "admin"
    When I press "Accept as reviewed"
    And I click on "Accept as reviewed" "button" in the "Accept as reviewed" "dialogue"
    And I click on "[data-region='siteguardian-item'][aria-label^='Otto Oldboss']" "css_element"
    And I press "Take away selected roles"
    Then I should see "Otto Oldboss" in the "Take away roles" "dialogue"
    When I click on "Run now" "button" in the "Take away roles" "dialogue"
    Then I should not see "Otto Oldboss"

  @accessibility
  Scenario: The tabs meet the rules for accessibility
    Given the task "core\task\cache_cron_task" has failed with "Disk is full"
    And I am on the "tool_siteguardian > Files" page logged in as "admin"
    Then the "[data-region='siteguardian']" "css_element" should meet accessibility standards
    When I am on the "tool_siteguardian > Courses" page
    And I press "Add recommended policies"
    Then the "[data-region='siteguardian']" "css_element" should meet accessibility standards
    When I am on the "tool_siteguardian > Upgrade" page
    Then the "[data-region='siteguardian']" "css_element" should meet accessibility standards
    When I am on the "tool_siteguardian > Failed tasks" page
    Then the "[data-region='siteguardian']" "css_element" should meet accessibility standards
    When I am on the "tool_siteguardian > Rights" page
    Then the "[data-region='siteguardian']" "css_element" should meet accessibility standards
    When I am on the "tool_siteguardian > Log" page
    Then the "[data-region='siteguardian']" "css_element" should meet accessibility standards
