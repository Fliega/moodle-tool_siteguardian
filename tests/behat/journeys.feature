@tool @tool_siteguardian @javascript
Feature: Keep working when others change the site or the login ends
  In order to trust what a page of the site administration tells me
  As one of several administrators
  I need clear answers when somebody was faster or my session is over

  Background:
    Given the following "courses" exist:
      | fullname                    | shortname | startdate      | enddate        |
      | Copy of Dosage <5 mg & more | D1        | ##1 Jan 2020## | ##1 Jul 2020## |
      | Copy of Law & Order         | D2        | ##1 Jan 2020## | ##1 Jul 2020## |
    And the course "D1" was created 1500 days ago
    And the course "D2" was created 1500 days ago

  Scenario: Two people delete the same policy
    Given I am on the "tool_siteguardian > Courses" page logged in as "admin"
    And I press "Add recommended policies"
    And I open a tab named "second" on the "tool_siteguardian > Courses" page
    And I press "Delete Delete courses two years after their end"
    And I click on "Delete policy" "button" in the "Delete policy" "dialogue"
    And I should not see "Delete courses two years after their end"
    When I switch to the main tab
    And I press "Delete Delete courses two years after their end"
    And I click on "Delete policy" "button" in the "Delete policy" "dialogue"
    Then I should not see "Delete courses two years after their end"
    And I should see "Hide courses half a year after their end"
    And "Error" "dialogue" should not exist

  Scenario: Archive courses with signs in their names and show one again in two windows
    Given I am on the "tool_siteguardian > Courses" page logged in as "admin"
    When I click on "[data-region='siteguardian-item']" "css_element" in the "Copy of Dosage <5 mg & more" "table_row"
    And I press "Archive selected"
    Then I should see "Copy of Dosage <5 mg & more" in the "Archive empty and test courses" "dialogue"
    And I should not see "Law & Order" in the "Archive empty and test courses" "dialogue"
    When I click on "Run now" "button" in the "Archive empty and test courses" "dialogue"
    And I open a tab named "second" on the "tool_siteguardian > Courses" page
    And I press "Make visible"
    And "Make visible" "button" should not exist
    And I switch to the main tab
    And I press "Make visible"
    Then "Make visible" "button" should not exist
    And "Error" "dialogue" should not exist

  Scenario: The login ends before a version is chosen
    Given I log in as "admin"
    And I run the scheduled task "\tool_siteguardian\task\daily_hygiene_scan"
    And I am on the "tool_siteguardian > Upgrade" page
    And the login of "admin" ends for Site Guardian
    When I press "Check"
    And I set the field "Username" to "admin"
    And I set the field "Password" to "admin"
    And I press "Log in"
    Then I should see "No configuration was approved yet"
    And "Check" "button" should exist

  Scenario: The login ends before a policy is deleted
    Given I am on the "tool_siteguardian > Courses" page logged in as "admin"
    And I press "Add recommended policies"
    And the login of "admin" ends for Site Guardian
    When I press "Delete Delete courses two years after their end"
    And I click on "Delete policy" "button" in the "Delete policy" "dialogue"
    And I set the field "Username" to "admin"
    And I set the field "Password" to "admin"
    And I press "Log in"
    And I am on the "tool_siteguardian > Courses" page
    Then I should see "Delete courses two years after their end"

  Scenario: A manager without the site configuration has no way to change something
    Given the following "users" exist:
      | username | firstname | lastname |
      | mara     | Mara      | O'Brien  |
    And the following "role assigns" exist:
      | user | role    | contextlevel | reference |
      | mara | manager | System       |           |
    And I log in as "admin"
    And I run the scheduled task "\tool_siteguardian\task\daily_hygiene_scan"
    And I log out
    When I am on the "tool_siteguardian > Courses" page logged in as "mara"
    Then I should see "Copy of Law & Order"
    And "Archive selected" "button" should not exist
    And "Add policy" "button" should not exist
    When I am on the "tool_siteguardian > Rights" page
    Then "Accept as reviewed" "button" should not exist
    When I am on the "tool_siteguardian > Upgrade" page
    Then "Check" "button" should not exist
    When I am on the "tool_siteguardian > Monitoring" page
    Then "Create new token" "button" should not exist
    And "Open the settings" "link" should not exist

  Scenario: Copy a command where the browser forbids it
    Given I am on the "tool_siteguardian > Monitoring" page logged in as "admin"
    And the browser forbids copying for Site Guardian
    When I click on ".siteguardian-command [data-action='siteguardian-copy']" "css_element"
    Then I should see "The text is marked"
